<?php
/**
 * Parse Burnaby daily "Permits Issued" PDFs (pdftotext -layout output) into records.
 *
 * Each permit is a block that always contains the literal headings "Applicant Name",
 * "Contractor Name" and "Description", which is what makes the blocks splittable — the
 * columnar header rows above them wrap unpredictably, so anchoring on those three labels
 * is far more reliable than trying to read the table by column position.
 *
 * Some files in the same folder are monthly TABULATION reports (a summary matrix with rows
 * like "SFD/Duplex" and "Multiplex"), not permit listings. They carry no per-permit detail
 * and are skipped.
 */

function parseReport(string $text, string $sourceFile): array
{
    // Tabulation reports have no permit blocks; cheap early exit.
    if (!str_contains($text, 'Applicant Name')) return [];

    $issued = null;
    if (preg_match('/Permits Issued On:\s*(.+)/', $text, $m)) $issued = trim($m[1]);

    // Split on the "Site Address" header that opens every permit block.
    $chunks = preg_split('/^\s*Site Address\s+Legal Description.*$/m', $text);
    array_shift($chunks); // preamble before the first permit

    $out = [];
    foreach ($chunks as $c) {
        $lines = array_values(array_filter(array_map('rtrim', explode("\n", $c)), fn($l) => trim($l) !== ''));
        if (!$lines) continue;

        $rec = [
            'source_file' => $sourceFile, 'issued_on' => $issued,
            'address' => null, 'permit_no' => null, 'permit_category' => null,
            'type_of_change' => null, 'value' => null, 'units' => null,
            'applicant' => null, 'contractor' => null, 'contractor_address' => null,
            'description' => null, 'zone' => null,
        ];

        // Row 1 of the body carries address, permit number, category and value.
        foreach ($lines as $l) {
            if (preg_match('/^\s*(.+?)\s+LOT:?.*?\s(\w+\d{2}-\d{4,6})\s+(.+?)\s+\$([\d,]+\.\d{2})/', $l, $m)) {
                $rec['address']         = trim($m[1]);
                $rec['permit_no']       = trim($m[2]);
                $rec['permit_category'] = trim($m[3]);
                $rec['value']           = (float) str_replace(',', '', $m[4]);
                break;
            }
        }
        // Fallbacks when the row wrapped differently.
        if (!$rec['permit_no'] && preg_match('/\b([A-Z]{3,4}\d{2}-\d{4,6})\b/', $c, $m)) $rec['permit_no'] = $m[1];
        if (!$rec['value'] && preg_match('/\$([\d,]+\.\d{2})/', $c, $m)) $rec['value'] = (float) str_replace(',', '', $m[1]);
        if (!$rec['address'] && preg_match('/^\s*([0-9][^\n]*?)\s+LOT:?/m', $c, $m)) $rec['address'] = trim($m[1]);
        // A long address wraps: "S1 - 72 SPRINGER" on the first line, "AVE" on the next at
        // the left margin (ordinary continuation lines are indented into the legal-description
        // column instead). Stitch the two back together.
        if ($rec['address'] && preg_match('/^\s*\S.*
(\S[^
]{0,24})\s*$/m', $c, $mw)) {
            $cont = trim($mw[1]);
            if ($cont !== '' && preg_match('/^[A-Z0-9 .\\-]{2,24}$/', $cont)
                && !preg_match('/^(LOT|LOTS|PLAN|GROUP|DISTRICT|R\d|CD|Applicant|Contractor|Description)\b/i', $cont)) {
                $rec['address'] = trim($rec['address'] . ' ' . $cont);
            }
        }

        // "(Residential)" / "(Commercial)" followed by the unit count on the same line.
        if (preg_match('/\((Residential|Commercial|Industrial|Institutional)\)\s+(\d+)/', $c, $m)) {
            $rec['permit_category'] = $m[1];
            $rec['units'] = (int) $m[2];
        } elseif (preg_match('/\((Residential|Commercial|Industrial|Institutional)\)/', $c, $m)) {
            $rec['permit_category'] = $m[1];
        }

        // The value is right-aligned at the end of a line that also holds other columns,
        // so anchoring to a whole line never matched and left every record null.
        if (preg_match('/\s(New Sub Permit|New|Alteration|Addition|Demolition|Repair|Replacement)\s*$/m', $c, $m))
            $rec['type_of_change'] = trim($m[1]);
        if (preg_match('/^\s{6,}([A-Z][A-Z0-9\-]{0,8})\s*$/m', $c, $m)) $rec['zone'] = trim($m[1]);

        // Label-anchored fields.
        if (preg_match('/Applicant Name\s*\n\s*(.+)/', $c, $m)) $rec['applicant'] = trim($m[1]);
        // Contractor is sometimes genuinely blank (applicant withheld under the FOI Act).
        // Matching ".+" after the header then skipped the empty line and captured the next
        // label instead, yielding contractor = "Description".
        if (preg_match('/Contractor Name\s+Contractor Address\s*
(.*)/', $c, $m)
            && trim($m[1]) !== ''
            && !preg_match('/^\s*(Description|Applicant Name|Site Address)\s*$/', $m[1])) {
            $line = $m[1];
            // Contractor and its address sit in two columns separated by a run of spaces.
            if (preg_match('/^(.*?)\s{2,}(.+)$/', trim($line), $mm)) {
                $rec['contractor'] = trim($mm[1]);
                $rec['contractor_address'] = trim($mm[2]);
            } else $rec['contractor'] = trim($line);
        }
        if (preg_match('/Description\s*\n(.+?)(?:\n\s*\n|\z)/s', $c, $m))
            $rec['description'] = trim(preg_replace('/\s+/', ' ', $m[1]));

        if ($rec['permit_no']) $out[] = $rec;
    }
    return $out;
}

/**
 * Classify a permit as duplex / triplex / fourplex / sixplex, or null.
 *
 * "N Primary Dwelling Units" is the signal, NOT "Total units: N". The two differ whenever
 * a secondary suite is involved, and conflating them is wrong in both directions:
 *   "1 Primary Dwelling Unit, 1 Secondary Suite (Total units: 2)"   house + suite, not a duplex
 *   "3 Primary Dwelling Units, 1 Secondary Suite (Total units: 4)"  triplex, not a fourplex
 * Burnaby counts a secondary suite as a unit for totals, but it does not make the building
 * a multiplex, which is what we are actually looking for.
 */
function classify(array $r): ?string
{
    $d = strtolower((string) $r['description']);
    $map = [2 => 'duplex', 3 => 'triplex', 4 => 'fourplex', 6 => 'sixplex'];

    // Explicit wording from the city wins outright.
    if (preg_match('/\bduplex\b/', $d))             return 'duplex';
    if (preg_match('/\btriplex\b/', $d))            return 'triplex';
    if (preg_match('/\b(four|4)[\s-]*plex\b/', $d)) return 'fourplex';
    if (preg_match('/\b(six|6)[\s-]*plex\b/', $d))  return 'sixplex';

    // Otherwise count PRIMARY dwelling units only.
    if (preg_match('/(\d+)\s+primary\s+dwelling\s+units?/', $d, $m)) {
        return $map[(int) $m[1]] ?? null;
    }

    // Last resort: the Number of Units column, which is 0 on most new builds and so
    // rarely contributes — but when populated it is the city's own figure.
    if (!empty($r['units']) && isset($map[(int) $r['units']])) {
        return $map[(int) $r['units']];
    }
    return null;
}
