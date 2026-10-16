<?php
require __DIR__ . '/match.php';

/** One row per PROJECT, with the builder's BC Housing licence and contact details. */
$projects = json_decode(file_get_contents(__DIR__ . '/projects.json'), true);
$index    = json_decode(file_get_contents(__DIR__ . '/bch/registry_index.json'), true);

$byNorm = []; $byTight = [];
foreach ($index as $r) {
    $n = normName($r['name']); $t = tightName($r['name']);
    if ($n !== '') $byNorm[$n][] = $r;
    if ($t !== '') $byTight[$t][] = $r;
}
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

$out = fopen(__DIR__ . '/burnaby-multiplex-projects.csv', 'w');
fwrite($out, "\xEF\xBB\xBF");
fputcsv($out, ['Type','Units','Address','FirstIssued','LastIssued','Value',
               'MasterPermit','Permits','PermitCount',
               'Builder','BuilderAddress','Applicant',
               'Licence','RegisteredName','LicenceType','LicenceStatus','LicenceExpiry',
               'Phone','AltPhone','Fax','Website',
               'Owners','Owner1','Owner2','Owner3','Owner4',
               'RegCity','RegPostal','MatchType','Description']);

$withPhone = 0; $unmatched = 0;
foreach ($projects as $p) {
    [$rows, $how] = $p['contractor'] !== '' ? resolve($p['contractor'], $byNorm, $byTight) : [[], 'none'];
    $lic = $rows[0]['licence_no'] ?? null;
    $d   = $lic ? ($detail[$lic] ?? []) : [];
    $own = splitOwners($d['responsible'] ?? null);
    $phone = normPhone($d['phone'] ?? null);
    if ($phone) $withPhone++;
    if ($how === 'none') $unmatched++;

    fputcsv($out, [
        $p['plex'], $p['units'], $p['address'], $p['first_issued'], $p['last_issued'],
        $p['value'] ? number_format($p['value'], 2, '.', '') : '',
        $p['master_permit'], $p['permits'], $p['permit_count'],
        $p['contractor'], $p['contractor_address'], $p['applicant'],
        $lic ?? '', implode(' / ', array_unique(array_column($rows, 'name'))),
        $d['licence_type'] ?? '', $d['status'] ?? '', $d['expiry_date'] ?? '',
        $phone ?? '', normPhone($d['phone_alt'] ?? null) ?? '', normPhone($d['fax'] ?? null) ?? '',
        $d['website'] ?? '',
        count($own), $own[0] ?? '', $own[1] ?? '', $own[2] ?? '', $own[3] ?? '',
        $d['city'] ?? '', $d['postal'] ?? '', $how, $p['description'],
    ]);
}
fclose($out);
printf("  projects=%d  with phone=%d (%d%%)  unmatched builders=%d\n",
    count($projects), $withPhone, round($withPhone / count($projects) * 100), $unmatched);
