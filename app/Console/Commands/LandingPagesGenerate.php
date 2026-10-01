<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Create one "Top Realtor" landing page per area an agent actually works.
 *
 * Why this exists: the footer's Top Realtor column is built from agent_landing_pages,
 * one link per row. Rows were only ever created by hand through the admin UI, so Randy
 * had 11, Nav 18, and Saeed and Sharene none at all — which is why Saeed's footer had no
 * Top Realtor block. Hand-entry does not scale to 34 Burnaby neighbourhoods.
 *
 * Everything written here is the agent's OWN data:
 *   - areas come from /neighbourhoods, which is already territory-scoped per agent
 *   - counts and prices come from that same endpoint, per area, live from MLS
 *   - badges and career stats are copied from THIS agent's settings, or left empty
 *
 * Deliberately NOT generated: value_prop_cards and testimonials. The page component does
 * not render either, and inventing client quotes for an area an agent may never have sold
 * in is not something a generator should do. The hand-written pages have them; generated
 * ones simply do not.
 */
class LandingPagesGenerate extends Command
{
    protected $signature = 'landing-pages:generate
        {slug : agent slug}
        {--limit=0 : cap the number of areas (0 = all)}
        {--min-active=1 : skip areas with fewer than this many active listings}
        {--dry-run : show what would be created, write nothing}
        {--force : run even for an agent marked seo_managed = false}';

    protected $description = "Create Top Realtor landing pages for every area an agent works";

    public function handle(): int
    {
        $slug  = (string) $this->argument('slug');
        $agent = DB::table('agents')->where('slug', $slug)->first();
        if (! $agent) {
            $this->error("No agent with slug '{$slug}'");
            return self::FAILURE;
        }

        // Generic builds are out of scope. Sharene's site is one: its /neighbourhoods
        // returns 87 areas across Surrey AND Vancouver for a Vancouver westside agent, so
        // generating from it would produce "Top Realtor in Whalley" at a scale that reads
        // as doorway pages. The flag lives on the agent so the next generator or audit can
        // ask the same question without copying a denylist.
        if (! $agent->seo_managed && ! $this->option('force')) {
            $this->warn("'{$slug}' is marked seo_managed = false (generic build). Nothing generated.");
            $this->line('  Pass --force if this is deliberate.');
            return self::SUCCESS;
        }

        $areas = $this->fetchNeighbourhoods($slug);
        if (! $areas) {
            $this->error('No neighbourhoods returned — nothing to generate.');
            return self::FAILURE;
        }

        $minActive = max(0, (int) $this->option('min-active'));
        $areas = array_values(array_filter($areas, fn ($a) => (int) ($a['active_count'] ?? 0) >= $minActive));
        if ($limit = (int) $this->option('limit')) {
            $areas = array_slice($areas, 0, $limit);
        }

        $settings = DB::table('agent_settings')->where('agent_id', $agent->id)->first();
        $hero     = json_decode($settings->hero_stats ?? '{}', true) ?: [];
        $badges   = array_values(array_filter(array_map(
            fn ($a) => is_array($a) ? ($a['label'] ?? null) : $a,
            json_decode($settings->achievements ?? '[]', true) ?: []
        )));
        $teamName = $settings->team_name ?? null;
        $byline   = $teamName ? "{$agent->name} & the {$teamName}" : $agent->name;

        $dry = (bool) $this->option('dry-run');
        $created = 0; $skipped = 0;

        // One page per city as well as per area: the city page is the hub the area pages
        // sit under, and the footer sorts it to the top of the column.
        $cities = [];
        foreach ($areas as $a) {
            $city = trim((string) ($a['city'] ?? ''));
            if ($city !== '') $cities[$city] = true;
        }

        foreach (array_keys($cities) as $city) {
            $row = $this->buildRow($agent, $byline, $badges, $hero, [
                'city' => $city, 'name' => $city, 'slug' => null,
                'active_count' => $this->sumActive($areas, $city),
                'sold_30d' => $this->sumSold($areas, $city),
                'avg_sold_price' => $this->avgSold($areas, $city),
            ], true);
            [$c, $s] = $this->persist($row, $dry);
            $created += $c; $skipped += $s;
        }

        foreach ($areas as $a) {
            if (empty($a['slug']) || empty($a['city'])) { $skipped++; continue; }
            $row = $this->buildRow($agent, $byline, $badges, $hero, $a, false);
            [$c, $s] = $this->persist($row, $dry);
            $created += $c; $skipped += $s;
        }

        $this->line('');
        $this->info(($dry ? '[dry run] would create ' : 'created ') . $created . ' page(s); skipped ' . $skipped . ' (already present or unusable)');
        return self::SUCCESS;
    }

    /** @return array<int,array<string,mixed>> */
    private function fetchNeighbourhoods(string $slug): array
    {
        // cURL, not the http:// stream wrapper: PHP sets its own Host header there and the
        // Laravel app routes by domain, so the request landed on the wrong vhost and
        // returned nothing.
        $ch = curl_init("http://127.0.0.1:8082/api-internal/agent/{$slug}/neighbourhoods");
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => ['Host: website.pixilink.com', 'Accept: application/json'],
            CURLOPT_TIMEOUT        => 45,
        ]);
        $raw = curl_exec($ch);
        curl_close($ch);
        $d   = json_decode((string) $raw, true);
        $rows = $d['data'] ?? $d;
        return is_array($rows) ? $rows : [];
    }

    private function sumActive(array $areas, string $city): int
    {
        return (int) array_sum(array_map(fn ($a) => ($a['city'] ?? '') === $city ? (int) ($a['active_count'] ?? 0) : 0, $areas));
    }

    private function sumSold(array $areas, string $city): int
    {
        return (int) array_sum(array_map(fn ($a) => ($a['city'] ?? '') === $city ? (int) ($a['sold_30d'] ?? 0) : 0, $areas));
    }

    private function avgSold(array $areas, string $city): ?int
    {
        $vals = [];
        foreach ($areas as $a) {
            if (($a['city'] ?? '') === $city && (int) ($a['avg_sold_price'] ?? 0) > 0) $vals[] = (int) $a['avg_sold_price'];
        }
        return $vals ? (int) round(array_sum($vals) / count($vals)) : null;
    }

    private function buildRow(object $agent, string $byline, array $badges, array $hero, array $area, bool $cityLevel): array
    {
        $city      = (string) ($area['city'] ?? '');
        $citySlug  = Str::slug($city);
        $areaName  = (string) ($area['name'] ?? $city);
        $areaSlug  = $cityLevel ? null : (string) $area['slug'];
        $label     = $cityLevel ? $city : $areaName;
        $where     = $cityLevel ? "{$city} BC" : "{$areaName}, {$city} BC";

        $active = (int) ($area['active_count'] ?? 0);
        $sold   = (int) ($area['sold_30d'] ?? 0);
        $avg    = (int) ($area['avg_sold_price'] ?? 0);

        // Real figures for THIS area, so no two pages carry the same description.
        $facts = [];
        if ($active > 0) $facts[] = number_format($active) . ' home' . ($active === 1 ? '' : 's') . ' for sale';
        if ($sold > 0) {
            $f = number_format($sold) . ' sold in the last 30 days';
            if ($avg > 0) $f .= ' averaging $' . number_format($avg);
            $facts[] = $f;
        }
        $factSentence = $facts ? ' Right now: ' . implode(', ', $facts) . '.' : '';

        $desc = "Looking for a top REALTOR® in {$label}? {$byline} works the {$where} market every day."
            . $factSentence
            . ' See sold prices, market stats and what homes in ' . $label . ' are really worth.';

        return [
            'agent_id'           => $agent->id,
            'city_slug'          => $citySlug,
            'city_display_name'  => $city,
            'area_slug'          => $areaSlug,
            'area_display_name'  => $cityLevel ? $city : $areaName,
            'province'           => 'BC',
            'respond_time_label' => '15 min',
            'award_badges'       => json_encode($badges),
            'stat_years_exp'     => $hero['years_experience'] ?? null,
            'stat_sold_volume'   => $hero['stat1_value'] ?? null,
            'stat_team_size'     => null,
            'stat_award_label'   => null,
            'value_prop_cards'   => json_encode([]),
            'testimonials'       => json_encode([]),
            'meta_title'         => "Top Realtor in {$where} | {$byline}",
            'meta_description'   => mb_substr($desc, 0, 300),
            'created_at'         => now(),
            'updated_at'         => now(),
        ];
    }

    /** @return array{0:int,1:int} [created, skipped] */
    private function persist(array $row, bool $dry): array
    {
        $exists = DB::table('agent_landing_pages')
            ->where('agent_id', $row['agent_id'])
            ->where('city_slug', $row['city_slug'])
            ->where(function ($q) use ($row) {
                $row['area_slug'] === null
                    ? $q->whereNull('area_slug')
                    : $q->where('area_slug', $row['area_slug']);
            })
            ->exists();

        if ($exists) return [0, 1];

        $label = $row['area_slug'] ? "{$row['city_slug']}/{$row['area_slug']}" : $row['city_slug'];
        if ($dry) {
            $this->line("  + {$label}");
            $this->line("      {$row['meta_title']}");
            return [1, 0];
        }
        DB::table('agent_landing_pages')->insert($row);
        $this->line("  + {$label}");
        return [1, 0];
    }
}
