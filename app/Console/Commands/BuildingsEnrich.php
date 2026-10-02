<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Fill in a newly-discovered building from the MLS listings that reference it.
 *
 * Buildings created by the discovery importer (import_source = 'discovery-auto') arrive
 * with a name, a city, a strata number and nothing else: all 1,446 of them are missing
 * levels, construction, amenities, maint_fees_inc, units_in_development and postalcode.
 *
 * Every value written here is RECORDED DATA from boards.listings_master, joined on
 * strata_no — 9,961 of 10,987 building strata numbers (91%) are present there. Nothing
 * is inferred and nothing is invented.
 *
 * Deliberately NOT filled, having been measured rather than assumed:
 *
 *   levels / construction — listings carry no building storey count. Deriving it from
 *     suite numbers was tested against 217 buildings with a known storey count and was
 *     right within +/-1 only 51% of the time (differences ranged to 1,106, because
 *     townhouse and large-complex numbering breaks the pattern). A coin flip is not a
 *     basis for stamping a construction type on someone's home.
 *
 *   bylaw_restrictions — strata rental restrictions were voided province-wide by Bill 44
 *     in November 2022. Copying a historic "RENTALS NOT ALLOWED" from an old listing
 *     would publish something that is no longer lawful. Age restrictions (55+) survive,
 *     but listings do not carry them.
 */
class BuildingsEnrich extends Command
{
    protected $signature = 'buildings:enrich
        {--source=discovery-auto : only buildings with this import_source (blank = any)}
        {--limit=0 : cap how many buildings to process}
        {--strata= : a single strata number, for spot checks}
        {--dry-run : report what would change, write nothing}';

    protected $description = 'Fill newly-discovered buildings from the MLS listings that reference them';

    /**
     * Tokens that describe what the maintenance fee covers, as opposed to a facility the
     * building has. MLS merges both into one `amenity` string; buildings store them in
     * two columns, so the blob is split against this vocabulary.
     */
    private const FEE_TOKENS = [
        'caretaker', 'trash', 'garbage', 'garbage pickup', 'heat', 'hot water', 'water',
        'gas', 'management', 'sewer', 'snow removal', 'taxes', 'recreation facility',
        'recreation facilities', 'cable', 'electricity', 'sewerage', 'ground maintenance',
        'gardening', 'insurance',
    ];

    /**
     * Tokens that are a POLICY, not a facility. "Adult Oriented" arrives inside the same
     * amenity blob and would otherwise be published as though the building offered it.
     * It hints at an age restriction, but restricted_age is recorded as 19+/45+/55+/65+
     * and the blob does not say which — so it is dropped rather than guessed at.
     */
    private const NOT_AMENITIES = ['adult oriented', 'adult only', 'age restricted'];

    public function handle(): int
    {
        $b  = DB::connection('mysql_mlsr');
        $lb = DB::connection('mysql_boards');
        $dry = (bool) $this->option('dry-run');

        $q = $b->table('buildings')->whereNull('deleted_at')
            ->whereNotNull('strata_no')->whereRaw("TRIM(strata_no) NOT IN ('', '0')");

        if ($strata = $this->option('strata')) {
            $q->where('strata_no', $strata);
        } elseif ($src = $this->option('source')) {
            $q->where('import_source', $src);
        }
        if ($limit = (int) $this->option('limit')) {
            $q->limit($limit);
        }

        $rows = $q->get(['intid', 'id', 'name', 'city', 'strata_no', 'postalcode',
                         'amenities', 'maint_fees_inc', 'units_in_development', 'yearbuilt']);

        $this->info(($dry ? '[dry run] ' : '') . "Examining {$rows->count()} building(s)");
        $touched = 0; $fields = 0;

        foreach ($rows as $row) {
            // strata_no is indexed on listings_master (5.7M rows); wrapping it in
            // UPPER()/TRIM() drops the index and the query is killed by the statement
            // timeout. Match the stored value directly.
            $sn = trim((string) $row->strata_no);

            $listings = $lb->table('listings_master')->where('strata_no', $sn)
                ->limit(600)
                ->get(['postalcode', 'amenity', 'suite_no', 'yearbuilt']);

            if ($listings->isEmpty()) continue;
            if (($row->id ?? '') === '') { $this->warn('  skip — building has no primary key'); continue; }

            $update = [];

            if (! $row->postalcode) {
                $pc = $listings->pluck('postalcode')->filter()->first();
                if ($pc) $update['postalcode'] = strtoupper(trim($pc));
            }

            if (! $row->yearbuilt) {
                $yb = $listings->pluck('yearbuilt')->filter(fn ($y) => (int) $y > 1700)->first();
                if ($yb) $update['yearbuilt'] = (int) $yb;
            }

            // Distinct suites actually seen across every listing ever filed for this
            // strata. A floor, not a guess: the building has at least this many.
            if (! $row->units_in_development) {
                $suites = $listings->pluck('suite_no')->map(fn ($s) => trim((string) $s))
                    ->filter()->unique();
                if ($suites->count() > 1) $update['units_in_development'] = $suites->count();
            }

            if (! $row->amenities || ! $row->maint_fees_inc) {
                [$amenities, $fees] = $this->splitAmenityBlob($listings->pluck('amenity'));
                if (! $row->amenities && $amenities)      $update['amenities']      = $amenities;
                if (! $row->maint_fees_inc && $fees)      $update['maint_fees_inc'] = $fees;
            }

            if (! $update) continue;

            $touched++; $fields += count($update);
            $label = ($row->name ?: $sn) . ' (' . $row->city . ')';
            $this->line('  ' . $label . ' -> ' . implode(', ', array_map(
                fn ($k, $v) => $k . '=' . mb_substr((string) $v, 0, 38), array_keys($update), $update)));

            if (! $dry) {
                $update['updated'] = now();
                // Key on id, the actual primary key. intid is NULL for every
                // discovery-auto building, and Laravel turns where('intid', null) into
                // WHERE intid IS NULL — which matched all 1,446 rows on every iteration
                // and overwrote the lot with whichever building was processed last. The
                // symptom was all 1,446 sharing one identical amenity string.
                $b->table('buildings')->where('id', $row->id)->update($update);
            }
        }

        $this->info(($dry ? '[dry run] would update ' : 'updated ') . "{$touched} building(s), {$fields} field(s)");
        return self::SUCCESS;
    }

    /** @return array{0:string,1:string} [amenities, maint_fees_inc] */
    private function splitAmenityBlob(\Illuminate\Support\Collection $blobs): array
    {
        $amenities = []; $fees = [];
        foreach ($blobs as $blob) {
            foreach (preg_split('/[,;]/', (string) $blob) as $tok) {
                $tok = trim($tok);
                if ($tok === '') continue;
                $key = strtolower($tok);
                if (in_array($key, self::NOT_AMENITIES, true)) continue;
                if (in_array($key, self::FEE_TOKENS, true)) $fees[$key] = $tok;
                else $amenities[$key] = $tok;
            }
        }
        ksort($amenities); ksort($fees);
        return [implode(', ', $amenities), implode(', ', $fees)];
    }
}
