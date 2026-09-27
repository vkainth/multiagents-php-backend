<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Pulls development applications from municipal ArcGIS feeds.
 *
 * Idempotent on (source, source_id): re-running updates rather than duplicates. Rows the
 * feed stops returning are marked withdrawn rather than deleted, so a city dropping a
 * record for a day cannot quietly erase a neighbourhood's history.
 */
class DevelopmentsImport extends Command
{
    protected $signature = 'developments:import
        {--source= : Import only this source key from config/local_data.php}
        {--dry-run : Show what would change without writing}';

    protected $description = 'Import development applications from municipal open data';

    /** ArcGIS caps a page; 484 records today but the cap is what matters, not the count. */
    private const PAGE = 200;

    public function handle(): int
    {
        $sources = config('local_data.developments', []);
        if ($only = $this->option('source')) {
            $sources = array_intersect_key($sources, [$only => true]);
            if (! $sources) {
                $this->error("No source '{$only}' in config/local_data.developments");
                return self::FAILURE;
            }
        }

        $dry = (bool) $this->option('dry-run');
        $grandTotal = 0;

        foreach ($sources as $key => $cfg) {
            $this->line("== {$key} ({$cfg['city']})");
            $seen = [];
            $offset = 0;

            while (true) {
                try {
                    $res = Http::timeout(30)->get($cfg['url'], [
                        'where'             => '1=1',
                        'outFields'         => '*',
                        'f'                 => 'geojson',
                        'resultOffset'      => $offset,
                        'resultRecordCount' => self::PAGE,
                    ]);
                } catch (\Throwable $e) {
                    $this->error("  fetch failed at offset {$offset}: " . $e->getMessage());
                    break;
                }

                if (! $res->successful()) {
                    $this->error("  HTTP {$res->status()} at offset {$offset}");
                    break;
                }

                $features = $res->json()['features'] ?? [];
                if (! $features) break;

                foreach ($features as $f) {
                    $row = $this->shape($f, $cfg);
                    if (! $row) continue;

                    if (in_array($row['status'], $cfg['skip_statuses'] ?? [], true)) continue;

                    $seen[] = $row['source_id'];
                    $grandTotal++;

                    if ($dry) continue;

                    DB::table('local_developments')->updateOrInsert(
                        ['source' => $key, 'source_id' => $row['source_id']],
                        $row + ['source' => $key, 'last_seen_at' => now(), 'updated_at' => now(), 'created_at' => now()],
                    );
                }

                $offset += self::PAGE;
                if (count($features) < self::PAGE) break;
            }

            $this->info("  {$key}: " . count($seen) . ' current application(s)' . ($dry ? ' [DRY RUN]' : ''));

            if (! $dry && $seen) {
                // Anything the feed no longer lists. Kept, flagged, never deleted.
                $gone = DB::table('local_developments')
                    ->where('source', $key)->whereNotIn('source_id', $seen)
                    ->where(function ($q) { $q->whereNull('status')->orWhere('status', '!=', 'Withdrawn'); })
                    ->update(['status' => 'Withdrawn', 'updated_at' => now()]);
                if ($gone) $this->line("  {$gone} no longer listed — marked withdrawn");
            }
        }

        $this->newLine();
        $this->info("Total: {$grandTotal}");

        return self::SUCCESS;
    }

    /** One GeoJSON feature to one row, or null if it has nothing usable. */
    private function shape(array $feature, array $cfg): ?array
    {
        $a   = $feature['properties'] ?? [];
        $map = $cfg['map'];

        $sourceId = trim((string) ($a[$map['source_id']] ?? ''));
        if ($sourceId === '') return null;

        $desc = trim((string) ($a[$map['description']] ?? ''));

        // ArcGIS dates are epoch milliseconds.
        $submitted = $a[$map['submitted_on']] ?? null;
        $submittedOn = null;
        if (is_numeric($submitted) && $submitted > 0) {
            $submittedOn = Carbon::createFromTimestampMs((int) $submitted)->toDateString();
        }

        [$lat, $lng] = $this->centroid($feature['geometry'] ?? null);

        return [
            'source_id'    => $sourceId,
            'city'         => $cfg['city'],
            'title'        => $this->titleFrom($desc, $a[$map['address']] ?? null),
            'description'  => $desc !== '' ? $desc : null,
            'status'       => trim((string) ($a[$map['status']] ?? '')) ?: null,
            'applicant'    => trim((string) ($a[$map['applicant']] ?? '')) ?: null,
            'address'      => trim((string) ($a[$map['address']] ?? '')) ?: null,
            'submitted_on' => $submittedOn,
            'latitude'     => $lat,
            'longitude'    => $lng,
            'source_url'   => $cfg['portal'] ?? null,
        ];
    }

    /**
     * A short headline from the city's prose.
     *
     * Their descriptions open with "Project Proposal: To develop 21 Townhouse units." —
     * the first sentence is the headline and the rest is process detail.
     */
    private function titleFrom(string $desc, ?string $address): ?string
    {
        $clean = trim(preg_replace('/\s+/', ' ', $desc));
        $clean = preg_replace('/^Project Proposal:\s*/i', '', $clean);

        if ($clean === '') return $address ? 'Development application — ' . $address : null;

        $firstSentence = preg_split('/(?<=[.!?])\s/', $clean)[0] ?? $clean;

        return mb_substr(rtrim($firstSentence, ' .'), 0, 180);
    }

    /** Average of a polygon's outer ring — close enough to place a pin on a map. */
    private function centroid(?array $geometry): array
    {
        if (! $geometry) return [null, null];

        $ring = match ($geometry['type'] ?? '') {
            'Polygon'      => $geometry['coordinates'][0] ?? [],
            'MultiPolygon' => $geometry['coordinates'][0][0] ?? [],
            'Point'        => [$geometry['coordinates'] ?? []],
            default        => [],
        };

        $xs = []; $ys = [];
        foreach ($ring as $pt) {
            if (! isset($pt[0], $pt[1])) continue;
            $xs[] = (float) $pt[0];
            $ys[] = (float) $pt[1];
        }
        if (! $xs) return [null, null];

        return [round(array_sum($ys) / count($ys), 7), round(array_sum($xs) / count($xs), 7)];
    }
}
