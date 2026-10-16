<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Export bch_licensed_builders to CSV for Excel.
 *
 * CSV rather than .xlsx: no spreadsheet library is installed, and a real .xlsx would mean
 * adding one for a file Excel opens natively anyway. The BOM below is what makes Excel
 * read it as UTF-8 — without it, accented names in the registry render as mojibake.
 */
class BchBuildersExport extends Command
{
    protected $signature = 'bch:export
        {out : Path to write the CSV to}
        {--city= : Only rows whose source_city matches}
        {--status= : Only rows whose status matches (e.g. "In Good Standing")}
        {--owners-max=6 : How many owner columns to emit}';

    protected $description = 'Export BC Housing licensed builders to a CSV for Excel';

    public function handle(): int
    {
        $maxOwners = max(1, (int) $this->option('owners-max'));

        $q = DB::table('bch_licensed_builders')->orderBy('company');
        if ($city = $this->option('city'))     $q->where('source_city', $city);
        if ($status = $this->option('status')) $q->where('status', $status);

        $rows = $q->get();
        if ($rows->isEmpty()) { $this->warn('Nothing to export.'); return 0; }

        // First header is deliberately one bare word. fputcsv quotes any field
        // containing a space or "#", and a quoted first field sitting directly behind the
        // BOM is misread by parsers that do not strip the BOM before parsing (Excel does;
        // plenty do not). An unquoted first cell is unambiguous for everything.
        $headers = ['Licence', 'Company', 'Incorporation', 'Licence Type', 'Status',
                    'Approval', 'Expiry Date', 'Owners'];
        for ($i = 1; $i <= $maxOwners; $i++) $headers[] = "Owner $i";
        array_push($headers, 'Phone', 'Fax', 'Alternate Phone', 'Website',
                   'Address', 'City', 'Province', 'Postal Code', 'All Owners (raw)', 'Retrieved');

        $fh = fopen($this->argument('out'), 'w');
        // UTF-8 BOM so Excel does not mangle non-ASCII names.
        fwrite($fh, "\xEF\xBB\xBF");
        fputcsv($fh, $headers);

        foreach ($rows as $r) {
            $line = [$r->licence_no, $r->company, $r->incorporation, $r->licence_type,
                     $r->status, $r->status_detail, $r->expiry_date_raw, $r->owner_count];
            for ($i = 1; $i <= $maxOwners; $i++) { $c = "owner_$i"; $line[] = $r->$c ?? ''; }
            array_push($line, $r->phone, $r->fax, $r->phone_alt, $r->website,
                       $r->address, $r->city, $r->province, $r->postal, $r->responsible,
                       $r->fetched_at ? substr($r->fetched_at, 0, 10) : '');
            fputcsv($fh, $line);
        }
        fclose($fh);

        $this->info(sprintf('Wrote %d rows to %s', $rows->count(), $this->argument('out')));
        return 0;
    }
}
