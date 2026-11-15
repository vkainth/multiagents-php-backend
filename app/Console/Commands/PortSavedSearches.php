<?php

namespace App\Console\Commands;

use App\Services\MlsQueryTranslator;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Ports one legacy site's saved MLS searches into agent_saved_searches.
 *
 * Every search is EXECUTED during import, so the row records what it actually
 * returned rather than what it was expected to return. That distinction matters:
 * a clause can translate cleanly, run without error, and match nothing — which
 * is how 296 of 731 searches looked fine while being silently broken.
 */
class PortSavedSearches extends Command
{
    protected $signature = 'port:searches {site_id} {--agent= : target agent slug} {--dry-run}';
    protected $description = 'Port a legacy site\'s saved MLS searches (pixilink_360.mls_query)';

    public function handle(MlsQueryTranslator $tr): int
    {
        $siteId = (int) $this->argument('site_id');
        $slug   = (string) $this->option('agent');
        $dry    = (bool) $this->option('dry-run');

        $agent = DB::table('agents')->where('slug', $slug)->first();
        if (! $agent) { $this->error("No agent with slug '{$slug}'"); return 1; }

        $rows = DB::connection('mysql')->table('pixilink_360.mls_query')
                  ->where('site_id', $siteId)->orderBy('order')->orderBy('id')
                  ->get(['id', 'menu_title', 'slug', 'custom_slug', 'query']);

        if ($rows->isEmpty()) { $this->warn("No saved searches for site {$siteId}"); return 0; }

        $b = DB::connection('mysql_boards');
        $plan = [];
        $order = 0;

        foreach ($rows as $r) {
            $label = trim((string) ($r->menu_title ?: $r->slug));
            if ($label === '') continue;

            $res = $tr->translate((string) $r->query);
            $status = 'ok'; $count = null; $reason = $res['reason'];

            if ($res['predicate'] === null) {
                $status = 'dropped';
            } else {
                try {
                    $count = $b->table('bridge_vancouver')
                               ->where('MlsStatus', 'Active')
                               ->whereRaw($res['predicate'])
                               ->count();
                    if ($count === 0) { $status = 'empty'; $reason = 'returns nothing today'; }
                } catch (\Throwable $e) {
                    // Should not happen — the allowlist runs first — but a row
                    // that errors must be recorded, never silently published.
                    $status = 'dropped';
                    $reason = 'SQL error: ' . substr($e->getMessage(), 0, 90);
                }
            }

            $plan[] = [
                'label'        => $label,
                'slug'         => Str::slug($r->custom_slug ?: $r->slug ?: $label),
                'predicate'    => $res['predicate'],
                'source_query' => (string) $r->query,
                'status'       => $status,
                'drop_reason'  => $reason,
                'result_count' => $count,
                'sort_order'   => $order++,
            ];
        }

        $this->line('');
        foreach ($plan as $p) {
            $mark = ['ok' => ' ok ', 'empty' => 'EMPTY', 'dropped' => 'DROP'][$p['status']];
            $this->line(sprintf('  [%-5s] %-30s %-26s %s',
                $mark, substr($p['label'], 0, 30), $p['slug'],
                $p['status'] === 'ok' ? $p['result_count'] . ' listings' : (string) $p['drop_reason']));
        }

        $ok = count(array_filter($plan, fn ($p) => $p['status'] === 'ok'));
        $em = count(array_filter($plan, fn ($p) => $p['status'] === 'empty'));
        $dr = count(array_filter($plan, fn ($p) => $p['status'] === 'dropped'));
        $this->line('');
        $this->info("  {$ok} working · {$em} empty · {$dr} dropped  (of " . count($plan) . ')');

        if ($dry) { $this->warn('  DRY RUN — nothing written'); return 0; }

        DB::transaction(function () use ($agent, $plan) {
            DB::table('agent_saved_searches')->where('agent_id', $agent->id)->delete();
            foreach ($plan as $p) {
                DB::table('agent_saved_searches')->insert($p + [
                    'agent_id'   => $agent->id,
                    // Dropped searches are stored but not shown: the agent's
                    // intent stays on record and can be revisited.
                    'visible'    => $p['status'] !== 'dropped',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        });

        $this->info('  written: ' . DB::table('agent_saved_searches')->where('agent_id', $agent->id)->count() . ' rows');
        return 0;
    }
}
