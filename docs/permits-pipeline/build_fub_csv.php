<?php
/**
 * Follow Up Boss import file: ONE ROW PER BUILDER, not per project.
 *
 * Three changes from the project export, each forced by how FUB works:
 *
 * 1. FUB is a people CRM keyed on a person. 185 project rows collapse to 129 builders —
 *    28 builders run several projects and would otherwise import as duplicate contacts.
 *    Identity is the BC Housing licence number where we have one, which also merges name
 *    variants ("DUAL C CONSTRUCTION & MANAGEMENT INC" / "... MANAGEMENT" are one licence).
 *
 * 2. The contact is the PERSON responsible, not the company — FUB expects First/Last and
 *    an agent rings a person. The company goes in its own column, and every other owner is
 *    listed in Background so nobody is lost.
 *
 * 3. FUB dedupes on email first, phone second. The registry holds almost no emails (3 of
 *    1,682), so phone is the only key here. 16 builders have neither and are written to a
 *    separate file rather than imported as uncontactable rows.
 */

$fh = fopen(__DIR__ . '/burnaby-multiplex-projects.csv', 'r');
$h = fgetcsv($fh); $h[0] = preg_replace("/^\xEF\xBB\xBF/", '', $h[0]);
$rows = [];
while (($r = fgetcsv($fh)) !== false) $rows[] = array_combine($h, $r);
fclose($fh);

// Group into one entry per builder.
$groups = [];
foreach ($rows as $r) {
    if ($r['Licence'] !== '')      $key = 'LIC:' . $r['Licence'];
    elseif ($r['Builder'] !== '')  $key = 'NAME:' . strtoupper($r['Builder']);
    else continue;
    $groups[$key][] = $r;
}

/** "Jangbahadur Khera" -> [first, last]. Split on the FIRST space: BC registry writes
 *  given name(s) first, so the remainder is the surname. */
function splitPerson(string $n): array {
    $n = trim(preg_replace('/\s+/', ' ', $n));
    if ($n === '') return ['', ''];
    $i = strpos($n, ' ');
    return $i === false ? [$n, ''] : [substr($n, 0, $i), substr($n, $i + 1)];
}

$out  = fopen(__DIR__ . '/fub-burnaby-builders.csv', 'w');
$skip = fopen(__DIR__ . '/fub-burnaby-builders-NO-CONTACT.csv', 'w');
fwrite($out, "\xEF\xBB\xBF"); fwrite($skip, "\xEF\xBB\xBF");

// Column names FUB recognises on import.
// "Company" leads deliberately. fputcsv quotes any header containing a space, and a
// quoted first field sitting directly behind the UTF-8 BOM is misread by parsers that
// do not strip the BOM first. FUB maps columns by header NAME, not position, so the
// order is free to serve the file format.
$cols = ['Company','First Name','Last Name','Phone','Phone 2','Email','Website',
         'Address','City','State','Zip','Tags','Source','Stage','Background'];
fputcsv($out, $cols);
fputcsv($skip, $cols);

$imported = 0; $skipped = 0;
foreach ($groups as $set) {
    $f = $set[0];
    [$first, $last] = splitPerson($f['Owner1'] ?? '');
    if ($first === '') { $first = $f['Builder']; $last = ''; }   // company as the name of last resort

    $types = array_values(array_unique(array_column($set, 'Type')));
    sort($types);
    $units = array_sum(array_map(fn($r) => (int) $r['Units'], $set));
    $value = array_sum(array_map(fn($r) => (float) $r['Value'], $set));

    $otherOwners = array_values(array_filter([$f['Owner2'] ?? '', $f['Owner3'] ?? '', $f['Owner4'] ?? '']));

    // Tags drive segmentation in FUB, so they carry the facts an agent would filter on.
    $tags = array_merge(['Builder', 'Burnaby'], array_map(fn($t) => ucfirst($t), $types));
    if (count($set) >= 3) $tags[] = 'Active Builder';
    if (($f['LicenceStatus'] ?? '') !== '') $tags[] = 'Licensed';

    $bg = [];
    $bg[] = sprintf('%d multiplex project%s permitted in Burnaby (%s), %d dwelling units total.',
        count($set), count($set) === 1 ? '' : 's', implode(', ', $types), $units);
    if ($value > 0) $bg[] = 'Declared construction value: $' . number_format($value);
    if ($f['Licence'] !== '') {
        $bg[] = sprintf('BC Housing licence %s (%s) — %s, expires %s.',
            $f['Licence'], $f['LicenceType'] ?: 'n/a', $f['LicenceStatus'] ?: 'n/a', $f['LicenceExpiry'] ?: 'n/a');
    } else {
        $bg[] = 'No matching BC Housing licence found for this company name.';
    }
    if ($otherOwners) $bg[] = 'Other principals: ' . implode(', ', $otherOwners);
    $bg[] = 'Projects:';
    foreach ($set as $r) {
        $bg[] = sprintf('  • %s — %s (%s units), permit %s, issued %s',
            $r['Address'], $r['Type'], $r['Units'], $r['MasterPermit'] ?: $r['Permits'], $r['FirstIssued']);
    }

    $line = [
        $f['Builder'], $first, $last,
        $f['Phone'], $f['AltPhone'], $f['Email'] ?? '', $f['Website'],
        $f['BuilderAddress'] ?: '', $f['RegCity'] ?: 'Burnaby', 'BC', $f['RegPostal'],
        implode(', ', array_unique($tags)),
        'BC Housing / Burnaby Permits',
        'Lead',
        implode("\n", $bg),
    ];

    // No phone and no email: FUB cannot dedupe or contact it. Held back deliberately.
    if (trim((string) $f['Phone']) === '' && trim((string) ($f['Email'] ?? '')) === '') {
        fputcsv($skip, $line); $skipped++;
    } else {
        fputcsv($out, $line); $imported++;
    }
}
fclose($out); fclose($skip);
printf("  importable: %d   held back (no phone/email): %d   total builders: %d\n",
    $imported, $skipped, $imported + $skipped);
