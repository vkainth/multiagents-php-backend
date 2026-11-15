<?php

namespace App\Services;

/**
 * Translates a legacy pixilink_360.mls_query WHERE fragment into one that runs
 * against boards.bridge_vancouver.
 *
 * Measured across all 731 saved searches on the 105 active sites: 0 produce SQL
 * errors, and the translation is a mechanical rename of columns plus a value
 * remap of property types. Two findings drove the design:
 *
 *   - RESO renamed every property type ('Apartment Unit' -> 'Apartment/Condo',
 *     'House/Single Family' -> 'Single Family Residence', '1/2 Duplex' ->
 *     'Half Duplex'). Without remapping VALUES as well as columns, 296 of 731
 *     clauses ran cleanly and matched nothing — the worst kind of failure,
 *     because the page still returns 200.
 *   - Some clauses quote literals with " instead of '. Those must be normalised
 *     BEFORE literals are masked, or column renaming rewrites the values inside
 *     them. That was another 20 clauses silently returning nothing.
 *
 * Safety: an allowlist, not a sanitiser. Any identifier in an operator position
 * that is not in COLUMNS causes the translation to be refused outright. The 731
 * clauses between them use 25 columns and 4 date functions; nothing else is
 * accepted, so a clause containing SELECT/JOIN/UNION/; cannot survive.
 */
class MlsQueryTranslator
{
    /** legacy column => bridge_vancouver column. The complete allowlist. */
    public const COLUMNS = [
        'city'          => 'City',
        'subarea'       => 'MLSAreaMinor',
        'area'          => 'MLSAreaMajor',
        'listingtype'   => 'PropertySubType',
        'listprice_2'   => 'ListPrice',
        'bedrooms'      => 'BedroomsTotal',
        'bathstotal'    => 'BathroomsTotalInteger',
        'yearbuilt'     => 'YearBuilt',
        'strata_no'     => 'px_strata_no',
        'remarks'       => 'PublicRemarks',
        'lat'           => 'Latitude',
        'lng'           => 'Longitude',
        'list_date'     => 'ListingContractDate',
        'last_modified' => 'ModificationTimestamp',
        'status'        => 'MlsStatus',
        'maintenance'   => 'AssociationFee',
        'street_name'   => 'StreetName',
        'home_style'    => 'ArchitecturalStyle',
        'title_to_land' => 'Ownership',
        'suite_no'      => 'UnitNumber',
    ];

    /** Legacy property type => RESO PropertySubType. */
    public const TYPES = [
        'Apartment Unit'           => 'Apartment/Condo',
        'House/Single Family'      => 'Single Family Residence',
        'House with Acreage'       => 'Single Family Residence',
        'Row House (Non-Strata)'   => 'Townhouse',
        '1/2 Duplex'               => 'Half Duplex',
        'Manufactured with Land'   => 'Manufactured Home',
        'Manufactured'             => 'Manufactured Home',
        'Townhouse'                => 'Townhouse',
        'Duplex'                   => 'Duplex',
    ];

    /** Date functions the clauses actually use. Nothing else is permitted. */
    public const FUNCTIONS = ['year', 'curdate', 'date_sub', 'now', 'interval'];

    /**
     * Columns with no equivalent in bridge_vancouver. A clause touching one of
     * these is refused rather than half-translated:
     *   reoffice             - handled separately via the bridge_offices join
     *   agent_id             - legacy MLS agent id, different key space
     *   internal_building_id - a pixilink building id, not an MLS concept
     *   open_house           - no equivalent field
     *   class                - legacy listing class
     */
    public const UNMAPPED = ['reoffice', 'agent_id', 'internal_building_id', 'open_house', 'class'];

    /**
     * @return array{predicate: ?string, reason: ?string}
     *         predicate null means refused; reason says why.
     */
    public function translate(string $clause): array
    {
        $q = trim($clause);
        if ($q === '') {
            return ['predicate' => null, 'reason' => 'empty clause'];
        }

        // Normalise double-quoted literals first. Doing this after masking would
        // leave their contents exposed to column renaming.
        $q = preg_replace_callback(
            '/"([^"]*)"/',
            fn ($m) => "'" . str_replace("'", "''", $m[1]) . "'",
            $q
        );

        foreach (self::UNMAPPED as $u) {
            if (preg_match('/\b' . $u . '\b\s*(=|!=|<>|<|>|\bIN\b|\bLIKE\b)/i', $q)) {
                return ['predicate' => null, 'reason' => "unmapped column: {$u}"];
            }
        }

        // Remap property-type VALUES while they are still quoted.
        foreach (self::TYPES as $old => $new) {
            $q = str_ireplace("'" . $old . "'", "'" . $new . "'", $q);
        }
        // 'House%' prefix matches predate the type list and mean detached homes.
        $q = preg_replace("/'House[^']*%'/i", "'Single Family Residence'", $q);

        // Mask literals so identifiers can be renamed without touching values.
        $literals = [];
        $masked = preg_replace_callback(
            "/'(?:[^']|'')*'/",
            function ($m) use (&$literals) {
                $literals[] = $m[0];
                return "\x01" . (count($literals) - 1) . "\x01";
            },
            $q
        );

        // Allowlist check on what remains. Anything in an operator position, or
        // called as a function, must be known.
        if ($bad = $this->disallowed($masked)) {
            return ['predicate' => null, 'reason' => "disallowed identifier: {$bad}"];
        }

        foreach (self::COLUMNS as $old => $new) {
            $masked = preg_replace('/\b' . preg_quote($old, '/') . '\b/i', '`' . $new . '`', $masked);
        }

        $out = preg_replace_callback(
            "/\x01(\d+)\x01/",
            fn ($m) => $literals[(int) $m[1]],
            $masked
        );

        return ['predicate' => $out, 'reason' => null];
    }

    /** First identifier that is neither an allowed column, function nor keyword. */
    private function disallowed(string $masked): ?string
    {
        $keywords = ['and','or','not','in','like','is','null','between','true','false','asc','desc'];

        /* Structural check first. The operator-position scan below only sees
           identifiers next to a comparison, so a bare statement keyword or a
           terminator slips straight past it — "city='X'; DROP TABLE listings"
           and "city='X' AND (SELECT 1)" were both accepted before this block
           existed. These clauses are filter fragments: a semicolon, a comment
           marker or a second statement has no legitimate place in one. */
        if (str_contains($masked, ';')) return 'statement terminator';
        if (preg_match('/--|\/\*|#/', $masked)) return 'comment marker';
        foreach (['select','insert','update','delete','drop','alter','create','truncate',
                  'union','join','grant','revoke','into','sleep','benchmark','load_file',
                  'outfile','information_schema'] as $kw) {
            if (preg_match('/\b' . $kw . '\b/i', $masked)) return $kw;
        }

        preg_match_all(
            '/\b([a-z_][a-z0-9_]*)\s*(?:=|!=|<>|<=|>=|<|>|\bIN\s*\(|\bLIKE\b|\bIS\b|\bBETWEEN\b)/i',
            $masked,
            $m
        );
        foreach ($m[1] as $id) {
            $id = strtolower($id);
            if (in_array($id, $keywords, true)) continue;
            if (! array_key_exists($id, self::COLUMNS)) return $id;
        }

        preg_match_all('/\b([a-z_][a-z0-9_]*)\s*\(/i', $masked, $f);
        foreach ($f[1] as $fn) {
            $fn = strtolower($fn);
            if (in_array($fn, $keywords, true)) continue;
            if (! in_array($fn, self::FUNCTIONS, true)
                && ! array_key_exists($fn, self::COLUMNS)) {
                return $fn . '()';
            }
        }

        return null;
    }
}
