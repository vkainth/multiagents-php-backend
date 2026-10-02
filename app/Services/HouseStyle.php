<?php

namespace App\Services;

/**
 * The site's writing style, derived from the copy already published rather than invented.
 *
 * Measured across all 3,829 building descriptions currently live:
 *   Canadian spelling   storey 3605 / story 0, centre 1367 / center 0,
 *                       neighbourhood 3659 / neighborhood 0 — 100% clean
 *   Vocabulary          "suites" in 94%, "units" in 0% — not a preference, a rule
 *   Structure           100% open "{Name} is a …", 92% cite the Strata Plan
 *   Length              median 138 words, range 108–163
 *   Marketing language  effectively absent (only "sought-after", 1.3%)
 *
 * Those numbers are why this is a validator and not a style note. A corpus that
 * consistent is a specification; anything outside it reads as a different site.
 */
class HouseStyle
{
    /** US spelling => the Canadian form used on the site. */
    public const SPELLINGS = [
        'story'         => 'storey',
        'stories'       => 'storeys',
        'center'        => 'centre',
        'centers'       => 'centres',
        'neighborhood'  => 'neighbourhood',
        'neighborhoods' => 'neighbourhoods',
        'meter'         => 'metre',
        'meters'        => 'metres',
        'favorite'      => 'favourite',
        'color'         => 'colour',
        'colors'        => 'colours',
        'harbor'        => 'harbour',
        'theater'       => 'theatre',
        'fiber'         => 'fibre',
        'litre'         => 'litre',
        'labor'         => 'labour',
        'organization'  => 'organisation',
    ];

    /** Estate-agent language the existing copy does not use. */
    public const BANNED = [
        'stunning', 'luxurious', 'prestigious', 'breathtaking', 'nestled', 'boasts',
        'coveted', 'perfect for', 'dream home', 'must-see', 'opulent', 'exquisite',
        'unparalleled', 'oasis', 'gem', 'stone\'s throw', 'sun-drenched', 'lavish',
        'iconic', 'bustling', 'charming', 'cozy', 'serene retreat',
    ];

    public const MIN_WORDS = 95;
    public const MAX_WORDS = 185;

    /** The style section to append to any generation prompt. */
    public static function promptRules(): string
    {
        return <<<'TXT'
WRITING STYLE — match the existing site exactly:
- Canadian spelling without exception: storey, centre, neighbourhood, metre, colour.
  Never story/center/neighborhood when the Canadian form exists.
- Say "suites", never "units". The existing copy uses "units" zero times in 3,829
  descriptions.
- Open with the building name: "{Name} is a {n}-storey {construction} strata
  {building|development} located at {address} in the {subarea} neighbourhood of {city}, BC."
- Spell out storey counts under ten as words (three-storey); use numerals from ten up
  (31-storey).
- Cite the Strata Plan number when it is known: "registered under Strata Plan BCS2824".
- State facts plainly and state absences plainly — "does not offer shared amenity
  spaces" is correct and preferred over omitting it.
- No estate-agent language. No stunning, luxurious, prestigious, nestled, boasts,
  coveted, charming, iconic, perfect for. No exclamation marks.
- 110–160 words, one paragraph.
- Assert ONLY what the supplied data says. If a field is absent, say nothing about it —
  never infer a pet policy, amenity, or restriction that was not provided.
TXT;
    }

    /**
     * @return array<int,string> Human-readable violations; empty means it passes.
     */
    public static function validate(string $text, bool $checkLength = true, ?int $minWords = null): array
    {
        $problems = [];
        $plain = trim(strip_tags($text));

        foreach (self::SPELLINGS as $us => $ca) {
            if (preg_match('/\b' . preg_quote($us, '/') . '\b/i', $plain)) {
                $problems[] = "US spelling \"{$us}\" (use \"{$ca}\")";
            }
        }

        if (preg_match('/\bunits\b/i', $plain)) {
            $problems[] = 'says "units" — the site says "suites"';
        }

        // Word boundaries, not substring. A plain stripos() flagged 3,339 of 3,829 live
        // descriptions for "gem" — every one of them the word MANAGEMENT. The positive
        // control caught it; without that the validator would have rejected almost the
        // entire corpus it was derived from.
        foreach (self::BANNED as $word) {
            $pattern = '/(?<![a-z])' . preg_quote($word, '/') . '(?![a-z])/i';
            if (preg_match($pattern, $plain)) {
                $problems[] = "estate-agent language: \"{$word}\"";
            }
        }

        if (str_contains($plain, '!')) {
            $problems[] = 'exclamation mark';
        }

        // Taglines are one line and would fail the paragraph length rule by design, so
        // they are checked for spelling, vocabulary and tone but not for length.
        if ($checkLength) {
            // The floor is overridable because it has to be. A building we know six facts
            // about cannot honestly fill the 138 words the established copy averages —
            // demanding it would force the model to pad, and padding is precisely where
            // the invented pet policies came from. Shorter and true beats longer and
            // guessed.
            $floor = $minWords ?? self::MIN_WORDS;
            $words = str_word_count($plain);
            if ($words < $floor) $problems[] = "too short ({$words} words, minimum {$floor})";
            if ($words > self::MAX_WORDS) $problems[] = "too long ({$words} words, maximum " . self::MAX_WORDS . ')';
        }

        return $problems;
    }
}
