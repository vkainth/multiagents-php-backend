<?php
require __DIR__ . '/match.php';

/**
 * Join Burnaby duplex/fourplex/sixplex permits to BC Housing licensee contact details.
 * One row per permit; builder contact columns repeat where a builder has several permits.
 */
$permits = json_decode(file_get_contents(__DIR__ . '/plex_permits.json'), true);
$map     = json_decode(file_get_contents(__DIR__ . '/contractor_map.json'), true);

$detail = [];
foreach (file(__DIR__ . '/bch/builders.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $l) {
    $r = json_decode($l, true);
    if ($r && !empty($r['licence_no'])) $detail[(string) $r['licence_no']] = $r;
}

function normPhone(?string $raw): ?string {
    $d = preg_replace('/\D+/', '', (string) $raw);
    if (strlen($d) === 11 && str_starts_with($d, '1')) $d = substr($d, 1);
    if (strlen($d) !== 10) return trim((string) $raw) ?: null;
    return sprintf('%s-%s-%s', substr($d,0,3), substr($d,3,3), substr($d,6));
}
function splitOwners(?string $raw): array {
    $raw = trim((string) $raw);
    if ($raw === '') return [];
    return array_values(array_filter(array_map('trim',
        preg_split('/\s*,\s*|\s+and\s+/i', $raw, -1, PREG_SPLIT_NO_EMPTY))));
}

$out = fopen(__DIR__ . '/burnaby-multiplex-builders.csv', 'w');
fwrite($out, "\xEF\xBB\xBF");
fputcsv($out, ['Type','PermitNo','Issued','Address','Value','Description',
               'Contractor','ContractorAddress','Applicant',
               'Licence','RegisteredName','LicenceType','LicenceStatus','LicenceExpiry',
               'Phone','Fax','AltPhone','Website','Email',
               'Owners','Owner1','Owner2','Owner3','Owner4',
               'RegAddress','RegCity','RegPostal','MatchType']);

$rows = 0; $withPhone = 0; $unmatched = 0;
usort($permits, fn($a,$b) => [$a['plex'],$a['contractor']] <=> [$b['plex'],$b['contractor']]);

foreach ($permits as $p) {
    $c = trim((string) ($p['contractor'] ?? ''));
    $m = $map[$c] ?? ['how' => 'none', 'licences' => [], 'reg_names' => []];
    // A builder occasionally holds more than one licence (e.g. GC and Developer); the
    // first is used for contact details and the rest noted in RegisteredName.
    $lic = $m['licences'][0] ?? null;
    $d   = $lic ? ($detail[$lic] ?? []) : [];
    $own = splitOwners($d['responsible'] ?? null);
    $regNames = implode(' / ', array_unique($m['reg_names'] ?? []));

    $phone = normPhone($d['phone'] ?? null);
    if ($phone) $withPhone++;
    if ($m['how'] === 'none') $unmatched++;

    fputcsv($out, [
        $p['plex'], $p['permit_no'], $p['issued_on'], $p['address'],
        $p['value'] !== null ? number_format($p['value'], 2, '.', '') : '',
        $p['description'], $c, $p['contractor_address'], $p['applicant'],
        $lic ?? '', $regNames, $d['licence_type'] ?? '', $d['status'] ?? '', $d['expiry_date'] ?? '',
        $phone ?? '', normPhone($d['fax'] ?? null) ?? '', normPhone($d['phone_alt'] ?? null) ?? '',
        $d['website'] ?? '', $d['email'] ?? '',
        count($own), $own[0] ?? '', $own[1] ?? '', $own[2] ?? '', $own[3] ?? '',
        $d['address'] ?? '', $d['city'] ?? '', $d['postal'] ?? '', $m['how'],
    ]);
    $rows++;
}
fclose($out);
printf("  rows=%d  with phone=%d (%d%%)  permits whose builder is unmatched=%d\n",
    $rows, $withPhone, $rows ? round($withPhone/$rows*100) : 0, $unmatched);
