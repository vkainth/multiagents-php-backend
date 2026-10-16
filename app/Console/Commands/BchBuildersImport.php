<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Load a BC Housing registry scrape (JSONL) into bch_licensed_builders.
 *
 * Idempotent: upserts on licence_no, so re-running a wider or fresher pull updates rows
 * rather than duplicating them.
 */
class BchBuildersImport extends Command
{
    protected $signature = 'bch:import
        {file : Path to the JSONL produced by the collector}
        {--city= : Value to record in source_city}
        {--type= : Value to record in source_licence_type}
        {--dry-run : Parse and report without writing}';

    protected $description = 'Import BC Housing licensed-builder records from JSONL';

    /** "2027/May/31" -> 2027-05-31. Returns null on anything unexpected. */
    private function parseDate(?string $raw): ?string
    {
        $raw = trim((string) $raw);
        if ($raw === '') return null;
        $d = \DateTime::createFromFormat('Y/M/d', $raw);
        return $d ? $d->format('Y-m-d') : null;
    }

    /** "(604) 710-6645" and "604-771-0299" both -> 6047106645-style display form. */
    private function normPhone(?string $raw): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $raw);
        if (strlen($digits) === 11 && str_starts_with($digits, '1')) $digits = substr($digits, 1);
        if (strlen($digits) !== 10) return trim((string) $raw) ?: null;
        return sprintf('%s-%s-%s', substr($digits,0,3), substr($digits,3,3), substr($digits,6));
    }

    /**
     * "A, B, C and  D" -> [A, B, C, D]. The registry uses commas for all but the last
     * separator, which is " and " (usually with a double space after it).
     */
    private function splitOwners(?string $raw): array
    {
        $raw = trim((string) $raw);
        if ($raw === '') return [];
        $parts = preg_split('/\s*,\s*|\s+and\s+/i', $raw, -1, PREG_SPLIT_NO_EMPTY);
        $out = [];
        foreach ($parts as $p) {
            $p = trim(preg_replace('/\s+/', ' ', $p));
            if ($p !== '') $out[] = $p;
        }
        return $out;
    }

    public function handle(): int
    {
        $file = $this->argument('file');
        if (! is_readable($file)) { $this->error("Cannot read $file"); return 1; }

        $dry = (bool) $this->option('dry-run');
        $rows = 0; $written = 0; $maxOwners = 0; $bad = 0;

        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $r = json_decode($line, true);
            if (! $r || empty($r['licence_no'])) { $bad++; continue; }
            $rows++;

            $owners = $this->splitOwners($r['responsible'] ?? null);
            $maxOwners = max($maxOwners, count($owners));

            $data = [
                'company'             => $r['company'] ?? ($r['list_name'] ?? null),
                'incorporation'       => $r['incorporation'] ?? null,
                'licence_type'        => $r['licence_type'] ?? null,
                'status'              => $r['status'] ?? null,
                'status_detail'       => $r['status_detail'] ?? null,
                'expiry_date_raw'     => $r['expiry_date'] ?? null,
                'expiry_date'         => $this->parseDate($r['expiry_date'] ?? null),
                'closed_date_raw'     => $r['closed_date'] ?? null,
                'responsible'         => $r['responsible'] ?? null,
                'owner_count'         => count($owners),
                'address'             => $r['address'] ?? null,
                'city'                => $r['city'] ?? null,
                'province'            => $r['province'] ?? null,
                'postal'              => $r['postal'] ?? null,
                'phone'               => $this->normPhone($r['phone'] ?? null),
                'fax'                 => $this->normPhone($r['fax'] ?? null),
                'phone_alt'           => $this->normPhone($r['phone_alt'] ?? null),
                'website'             => $r['website'] ?? null,
                'email'               => $r['email'] ?? null,
                'source_city'         => $this->option('city'),
                'source_licence_type' => $this->option('type'),
                'fetched_at'          => $r['fetched_at'] ?? now(),
                'updated_at'          => now(),
            ];
            for ($i = 1; $i <= 20; $i++) $data["owner_$i"] = $owners[$i - 1] ?? null;

            if (! $dry) {
                DB::table('bch_licensed_builders')->updateOrInsert(
                    ['licence_no' => (string) $r['licence_no']],
                    $data + ['created_at' => now()]
                );
                $written++;
            }
        }

        $this->info(sprintf('%s %d rows (skipped %d malformed). Max owners seen: %d.',
            $dry ? 'Parsed' : 'Imported', $dry ? $rows : $written, $bad, $maxOwners));
        if ($maxOwners > 20) $this->warn("More than 10 owners on some rows — extras remain only in `responsible`.");
        return 0;
    }
}
