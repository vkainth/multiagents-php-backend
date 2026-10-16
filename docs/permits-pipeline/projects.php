<?php
require __DIR__ . '/parse_permits.php';
require __DIR__ . '/match.php';

/**
 * Collapse Burnaby permits to ONE ROW PER PROJECT.
 *
 * A single multiplex generates several permits: a MASTER BUILDING PERMIT covering the whole
 * development, then a "New Sub Permit" per building. 4475 Price Cres is the canonical shape
 * — one sixplex master plus three per-building permits each describing 2 units, which read
 * as three separate duplexes if taken at face value.
 *
 * Grouping key is the street address with any leading unit prefix removed ("2 - 5680
 * MONARCH ST" -> "5680 MONARCH ST"), because that prefix is the unit, not the site.
 *
 * Project size comes from the master permit where one exists — it is the city's own
 * statement of the whole development. Where no master appears (its permit predates the
 * published reports), the primary dwelling units across the child permits are summed.
 */

$all = [];
foreach (glob(__DIR__ . '/txt/*.txt') as $f) {
    $all = array_merge($all, parseReport(file_get_contents($f), basename($f, '.txt')));
}

// Keep new construction only. Alterations ("Solar Panel Installation to (UNIT 1 & 2)...")
// mention unit counts but are not new multiplex projects.
$plex = [];
foreach ($all as $r) {
    $c = classify($r);
    if (!$c) continue;
    if (!in_array($r['type_of_change'] ?? '', ['New', 'New Sub Permit'], true)) continue;
    $r['plex'] = $c;
    $plex[] = $r;
}

function baseAddress(string $a): string {
    $a = trim(preg_replace('/^\s*[0-9A-Z]{1,4}\s*-\s*/', '', $a));
    return strtoupper(trim(preg_replace('/\s+/', ' ', $a)));
}
function primaryUnits(string $d): ?int {
    if (preg_match('/(\d+)\s+primary\s+dwelling\s+units?/i', $d, $m)) return (int) $m[1];
    return null;
}
/**
 * A master permit is identified by type_of_change, NOT by the words "master building
 * permit" in the description — child permits REFERENCE their parent in prose ("All Fees
 * Paid Under Master Building Permit BLD25-01483"), so matching on the phrase picked
 * children as masters and reported 6011 Neville St as a duplex instead of a sixplex.
 */
function isMaster(array $r): bool {
    return ($r['type_of_change'] ?? '') === 'New';
}

$groups = [];
foreach ($plex as $r) {
    $k = baseAddress((string) $r['address']);
    if ($k === '') $k = 'UNKNOWN-' . $r['permit_no'];   // never merge unknowns together
    $groups[$k][] = $r;
}

$projects = [];
foreach ($groups as $addr => $set) {
    usort($set, fn($a, $b) => strcmp((string) $a['issued_on'], (string) $b['issued_on']));

    $masters = array_values(array_filter($set, 'isMaster'));
    // Several "New" permits can sit on one site; the project is the largest of them.
    usort($masters, fn($a, $b) => (primaryUnits((string) $b['description']) ?? 0)
                                 <=> (primaryUnits((string) $a['description']) ?? 0));
    $lead = $masters[0] ?? null;

    if ($lead) {
        $units = primaryUnits((string) $lead['description']);
        $type  = $lead['plex'];
    } else {
        // No master in the window — sum the children, which are each one building.
        $units = 0;
        foreach ($set as $r) $units += primaryUnits((string) $r['description']) ?? 0;
        $map   = [2 => 'duplex', 3 => 'triplex', 4 => 'fourplex', 6 => 'sixplex'];
        $type  = $map[$units] ?? $set[0]['plex'];
        $lead  = $set[0];
    }

    // Contractor: the master's, falling back to whichever child names one.
    $contractor = trim((string) ($lead['contractor'] ?? ''));
    if ($contractor === '') {
        foreach ($set as $r) if (trim((string) $r['contractor']) !== '') { $contractor = trim($r['contractor']); break; }
    }

    $dates  = array_values(array_filter(array_map(fn($r) => $r['issued_on'], $set)));
    $values = array_map(fn($r) => (float) ($r['value'] ?? 0), $set);

    $projects[] = [
        'address'       => $addr,
        'plex'          => $type,
        'units'         => $units ?: null,
        'permit_count'  => count($set),
        'master_permit' => $masters ? $masters[0]['permit_no'] : '',
        'permits'       => implode(' ', array_map(fn($r) => $r['permit_no'], $set)),
        'first_issued'  => $dates ? $dates[0] : '',
        'last_issued'   => $dates ? end($dates) : '',
        // Value is summed across the project's permits; a master often carries the full
        // construction value and children $0, but not always, so the sum is the safe total.
        'value'         => array_sum($values),
        'contractor'    => $contractor,
        'contractor_address' => $lead['contractor_address'] ?? '',
        'applicant'     => $lead['applicant'] ?? '',
        'description'   => $lead['description'] ?? '',
    ];
}

usort($projects, fn($a, $b) => [$a['plex'], $a['address']] <=> [$b['plex'], $b['address']]);
file_put_contents(__DIR__ . '/projects.json', json_encode($projects));

$t = [];
foreach ($projects as $p) $t[$p['plex']] = ($t[$p['plex']] ?? 0) + 1;
printf("  permits=%d -> projects=%d\n", count($plex), count($projects));
echo "  by type: "; foreach ($t as $k => $v) echo "$k=$v "; echo "\n";
printf("  distinct contractors: %d\n", count(array_unique(array_filter(array_column($projects, 'contractor')))));
