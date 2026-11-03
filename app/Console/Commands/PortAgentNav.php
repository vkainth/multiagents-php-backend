<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/*
 | Imports a legacy site's navigation into agent_nav_items.
 |
 | Source is pixilink_360.menus (type='top'), whose shape is defined by
 | Site::createMenu() in the legacy codebase:
 |
 |   { "menus":     [ {"menu":[k1,k2,...]}, ... ],
 |     "menuitems": { k: {type,label,url,table_id}, ... } }
 |
 | Element 0 of each group is the top-level item; the rest are its children.
 | Item types: label (dropdown heading, no link), custom (raw URL),
 | page (internal page by table_id), mls (saved search by table_id).
 |
 | mls items are the ones that matter most — on the sites being migrated they
 | are the neighbourhood searches that make up the bulk of the menu — so they
 | are resolved through mls_query to the new /condos-for-sale/{subarea} paths
 | rather than carried over as dead .html links.
 */
class PortAgentNav extends Command
{
    protected $signature = 'port:nav {site_id} {--agent= : target agent slug} {--dry-run}';
    protected $description = 'Import a legacy site nav (pixilink_360.menus) into agent_nav_items';

    public function handle(): int
    {
        $siteId = (int) $this->argument('site_id');
        $slug   = $this->option('agent');
        $dry    = (bool) $this->option('dry-run');

        $agent = DB::table('agents')->where('slug', $slug)->first();
        if (! $agent) { $this->error("No agent with slug '{$slug}'"); return 1; }

        $row = DB::connection('mysql')->table('pixilink_360.menus')
                 ->where('site', $siteId)->where('type', 'top')->first();
        if (! $row) { $this->error("No top menu for site {$siteId}"); return 1; }

        $j = json_decode($row->data);
        if (! $j || ! isset($j->menus)) { $this->error('Menu JSON unparsable'); return 1; }

        // Saved searches for this site, keyed by their row id, so 'mls' items resolve.
        $queries = DB::connection('mysql')->table('pixilink_360.mls_query')
                     ->where('site_id', $siteId)->get()->keyBy('id');

        // 'page' items carry table_id, which is agent_left_menu.left_menu_page_id.
        $pages = DB::connection('mysql')->table('pixilink_360.agent_left_menu')
                   ->where('site_id', $siteId)->get()->keyBy('left_menu_page_id');

        $planned = [];
        $sort = 0;

        foreach ($j->menus as $group) {
            $keys = array_values((array) ($group->menu ?? []));
            if (! $keys) continue;

            $parentPlan = null;
            foreach ($keys as $i => $k) {
                $it = $j->menuitems[$k] ?? ($j->menuitems->{$k} ?? null);
                if (! $it) continue;

                $label = trim((string) ($it->label ?? ''));
                if ($label === '') continue;

                $type = (string) ($it->type ?? 'custom');
                $href = $this->resolveHref($it, $type, $queries, $pages);

                $entry = [
                    'label' => $label,
                    'href' => $href,
                    'item_type' => $type,
                    'sort' => $i === 0 ? $sort++ : count($planned),
                ];

                if ($i === 0) { $parentPlan = $entry; $parentPlan['children'] = []; }
                else { $parentPlan['children'][] = $entry; }
            }
            if ($parentPlan) $planned[] = $parentPlan;
        }

        $this->line('');
        foreach ($planned as $p) {
            $this->line(sprintf('  %-8s %-30s %s', $p['item_type'], $p['label'], $p['href'] ?? '(dropdown)'));
            foreach ($p['children'] as $c) {
                $this->line(sprintf('      %-6s %-28s %s', $c['item_type'], $c['label'], $c['href'] ?? '-'));
            }
        }
        $top = count($planned);
        $kids = array_sum(array_map(fn($p) => count($p['children']), $planned));
        $this->line('');
        $this->info("  {$top} top-level, {$kids} children");

        if ($dry) { $this->warn('  DRY RUN — nothing written'); return 0; }

        DB::transaction(function () use ($agent, $planned) {
            DB::table('agent_nav_items')->where('agent_id', $agent->id)->delete();
            $order = 0;
            foreach ($planned as $p) {
                $pid = DB::table('agent_nav_items')->insertGetId([
                    'agent_id' => $agent->id, 'parent_id' => null,
                    'label' => $p['label'], 'href' => $p['href'],
                    'item_type' => $p['item_type'], 'sort_order' => $order++,
                    'visible' => 1, 'created_at' => now(), 'updated_at' => now(),
                ]);
                $corder = 0;
                foreach ($p['children'] as $c) {
                    DB::table('agent_nav_items')->insert([
                        'agent_id' => $agent->id, 'parent_id' => $pid,
                        'label' => $c['label'], 'href' => $c['href'],
                        'item_type' => $c['item_type'], 'sort_order' => $corder++,
                        'visible' => 1, 'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
            }
        });

        $n = DB::table('agent_nav_items')->where('agent_id', $agent->id)->count();
        $this->info("  wrote {$n} nav items for {$agent->slug}");
        return 0;
    }

    /** Legacy item -> a path that exists in the new system, or null for a heading. */
    private function resolveHref(object $it, string $type, $queries, $pages): ?string
    {
        if ($type === 'label') return null;

        if ($type === 'mls') {
            $q = $queries[$it->table_id ?? 0] ?? null;
            if (! $q) return null;
            // The legacy query's own slug is the neighbourhood; the new system serves
            // it from the subarea routes built for these searches.
            $sub = trim((string) ($q->custom_slug ?: $q->slug));
            return $sub !== '' ? '/condos-for-sale/' . $sub : null;
        }

        if ($type === 'page') {
            $p = $pages[$it->table_id ?? 0] ?? null;
            $legacy = $p ? trim((string) $p->slug) : '';
            if ($legacy === '' || $legacy === '-') return null;
            // Legacy slug -> the route that serves the same thing today. Anything not
            // listed keeps its own slug and is served by the [...page] catch-all from
            // agent_pages, so a site's bespoke pages survive without being enumerated.
            return [
                'home'                    => '/',
                'about-me'                => '/about',
                'buyers'                  => '/buying',
                'sellers'                 => '/selling',
                'contact'                 => '/contact-tara',
                'mls-listings-map-search' => '/search',
            ][$legacy] ?? '/' . $legacy;
        }

        $url = trim((string) ($it->url ?? ''));
        if ($url === '' || $url === '#') return null;

        // Legacy filtered-search filenames encode their subarea, e.g.
        // mls_new-loft-listings_yaletown.html?page=1&... Carrying those over verbatim
        // would put a dozen 404s in the menu, so map them onto the subarea page that
        // now serves the same neighbourhood. The loft-only filter is lost; a working
        // neighbourhood page beats a dead link, and the label still says LOFTS.
        if (preg_match('#mls_[a-z0-9-]*?_?([a-z0-9-]+)\.html#i', $url, $m)) {
            $sub = strtolower($m[1]);
            if ($sub !== '' && $sub !== 'html') return '/condos-for-sale/' . $sub;
        }
        // Bare legacy search pages: mls_yaletown.html -> /condos-for-sale/yaletown
        if (preg_match('#^/?mls_([a-z0-9-]+)\.html#i', $url, $m)) {
            return '/condos-for-sale/' . strtolower($m[1]);
        }

        // An absolute link back to the agent's own old domain is a link to a site we
        // are replacing; strip the host so it resolves on the new one.
        if (preg_match('#^https?://(?:www\.)?([^/]+)(/.*)?$#i', $url, $m)) {
            return $m[2] ?? '/';
        }
        return '/' . ltrim($url, '/');
    }
}
