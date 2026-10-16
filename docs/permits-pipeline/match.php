<?php
/**
 * Match Burnaby permit contractor names against the BC Housing registry index.
 *
 * The sources write names differently, so matching is on normalised keys rather than raw
 * strings. Exact-on-normalised only — no fuzzy/edit-distance matching, because attaching
 * the wrong builder's phone number is worse than leaving it blank.
 *
 * Three differences the normalisation has to absorb, all found by inspecting real misses:
 *   "0740396 BC LTD"  vs "0740396 B.C. Ltd."        punctuation inside an abbreviation, so
 *                                                    a space-insensitive key is also tried
 *   "... INC DBA MERIT HOMES"                        permits carry a doing-business-as name;
 *                                                    either side may be what is registered
 *   "IZ CONSTRUCTION INC" vs "IZ Construction Inc."  case and trailing corporate form
 */
function normName(string $s): string {
    $s = strtolower($s);
    $s = str_replace('&', ' and ', $s);
    $s = preg_replace('/[^a-z0-9 ]+/', ' ', $s);
    for ($i = 0; $i < 3; $i++) {
        $s = preg_replace('/\b(inc|incorporated|ltd|limited|corp|corporation|co|company|llp|lp|enterprises|holdings|group)\b\s*$/', ' ', trim($s));
    }
    return trim(preg_replace('/\s+/', ' ', $s));
}

/** Space-insensitive variant, so "b c" and "bc" collapse to the same key. */
function tightName(string $s): string { return str_replace(' ', '', normName($s)); }

/** A permit name may be "<legal> DBA <trade>"; either can be the registered one. */
function nameVariants(string $s): array {
    $out = [$s];
    if (preg_match('/^(.*?)\s+\bdba\b\s+(.*)$/i', $s, $m)) { $out[] = trim($m[1]); $out[] = trim($m[2]); }
    return array_values(array_unique(array_filter(array_map('trim', $out))));
}

/**
 * Resolve one permit contractor name to registry rows.
 * Returns [rows, how] where `how` records which key matched, so the output can be audited.
 */
function resolve(string $name, array $byNorm, array $byTight): array {
    foreach (nameVariants($name) as $v) {
        $k = normName($v);
        if ($k !== '' && isset($byNorm[$k]))  return [$byNorm[$k],  'exact'];
    }
    foreach (nameVariants($name) as $v) {
        $t = tightName($v);
        if ($t !== '' && isset($byTight[$t])) return [$byTight[$t], 'tight'];
    }
    return [[], 'none'];
}
