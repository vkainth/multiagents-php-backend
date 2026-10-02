<?php

namespace App\Console\Commands;

use App\Services\HouseStyle;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Write the description and tagline for a building, from its own recorded data.
 *
 * Deliberately the ONLY thing AI is asked to do here. buildings:enrich already fills the
 * facts from MLS, so this is a writing job, not a research one — which matters, because
 * the previous AI pass was asked to know things it could not. It produced "up to two
 * pets permitted, including large dogs" for a building whose no_pets, dogs and cats
 * columns were all empty: an invention about somebody's home that a buyer could act on.
 *
 * Three guards against that happening again:
 *   1. The prompt carries ONLY fields that are actually populated. An absent field is
 *      never mentioned, so there is nothing to extrapolate from.
 *   2. The instruction to assert only the supplied facts is repeated in the system
 *      prompt and again in the user message.
 *   3. Output is validated against HouseStyle before it is written, and a failure is
 *      retried once and then skipped. Nothing unvalidated reaches the database.
 */
class BuildingsDescribe extends Command
{
    protected $signature = 'buildings:describe
        {--source=discovery-auto : only buildings with this import_source (blank = any)}
        {--limit=25 : how many buildings to write (0 = all)}
        {--model=claude-haiku-4-5-20251001 : Anthropic model}
        {--dry-run : generate and validate, write nothing}';

    protected $description = 'Write house-style descriptions for buildings that have none';

    // Published Haiku 4.5 rates, per million tokens.
    private const USD_PER_M_IN  = 1.00;
    private const USD_PER_M_OUT = 5.00;

    public function handle(): int
    {
        $key = env('ANTHROPIC_API_KEY');
        if (! $key) {
            $this->error('ANTHROPIC_API_KEY is not set.');
            return self::FAILURE;
        }

        $b = DB::connection('mysql_mlsr');
        $q = $b->table('buildings')->whereNull('deleted_at')
            ->where(function ($x) { $x->whereNull('description')->orWhere('description', ''); });

        if ($src = $this->option('source')) $q->where('import_source', $src);
        if ($limit = (int) $this->option('limit')) $q->limit($limit);

        $rows = $q->get(['intid', 'name', 'city', 'subarea', 'strata_no', 'yearbuilt', 'levels',
                         'construction', 'units_in_development', 'units_in_strata', 'amenities',
                         'maint_fees_inc', 'postalcode', 'street_no', 'street_name', 'street_type',
                         'title_to_land', 'mgmt_name', 'restricted_age']);

        $dry = (bool) $this->option('dry-run');
        $this->info(($dry ? '[dry run] ' : '') . "Describing {$rows->count()} building(s) with " . $this->option('model'));

        $written = 0; $skipped = 0; $inTok = 0; $outTok = 0;

        foreach ($rows as $row) {
            $facts = $this->facts($row);
            // Too little to write from honestly. A description built from a name and a
            // city alone would have to pad, and padding is where invention starts.
            if (count($facts) < 4) {
                $this->line('  skip ' . ($row->name ?: $row->strata_no) . ' — only ' . count($facts) . ' known facts');
                $skipped++;
                continue;
            }

            $result = null;
            foreach ([1, 2] as $attempt) {
                $resp = $this->generate($key, $facts, $attempt > 1);
                if (! $resp) break;
                $inTok += $resp['in']; $outTok += $resp['out'];

                // Scale what we demand to what we actually know: roughly twelve words per
                // fact, floored at 65 and capped at the site standard.
                $floor = max(65, min(HouseStyle::MIN_WORDS, count($facts) * 12));
                $descProblems = HouseStyle::validate($resp['description'], true, $floor);
                $tagProblems  = HouseStyle::validate($resp['tagline'], false);
                if (! $descProblems && ! $tagProblems) { $result = $resp; break; }

                $this->line('    attempt ' . $attempt . ' rejected: '
                    . implode('; ', array_slice(array_merge($descProblems, $tagProblems), 0, 3)));
            }

            if (! $result) { $skipped++; continue; }

            $this->line('  ' . ($row->name ?: $row->strata_no) . ' (' . $row->city . ')');
            $this->line('    ' . $result['tagline']);
            if ($dry) { $this->line('    ' . mb_substr($result['description'], 0, 150) . '…'); }
            else {
                $b->table('buildings')->where('intid', $row->intid)->update([
                    'description' => $result['description'],
                    'tagline'     => $result['tagline'],
                    'updated'     => now(),
                ]);
            }
            $written++;
        }

        $cost = $inTok / 1_000_000 * self::USD_PER_M_IN + $outTok / 1_000_000 * self::USD_PER_M_OUT;
        $this->info(sprintf('%s%d written, %d skipped — %s in / %s out tokens, about $%.2f',
            $dry ? '[dry run] ' : '', $written, $skipped, number_format($inTok), number_format($outTok), $cost));

        return self::SUCCESS;
    }

    /** Only populated fields. An absent field is never mentioned to the model. */
    private function facts(object $r): array
    {
        $address = trim(implode(' ', array_filter([$r->street_no, $r->street_name, $r->street_type])));
        $map = [
            'Building name'        => $r->name,
            'Address'              => $address,
            'City'                 => $r->city,
            'Neighbourhood'        => $r->subarea,
            'Postal code'          => $r->postalcode,
            'Year built'           => $r->yearbuilt,
            'Storeys'              => $r->levels,
            'Construction'         => $r->construction,
            'Suites in development'=> $r->units_in_development,
            'Suites in strata'     => $r->units_in_strata,
            'Strata plan'          => $r->strata_no,
            'Title to land'        => $r->title_to_land,
            'Amenities'            => $r->amenities,
            'Maintenance fee includes' => $r->maint_fees_inc,
            'Managed by'           => $r->mgmt_name,
            'Age restriction'      => $r->restricted_age,
        ];
        return array_filter($map, fn ($v) => $v !== null && trim((string) $v) !== '' && trim((string) $v) !== '0');
    }

    /** @return array{description:string,tagline:string,in:int,out:int}|null */
    private function generate(string $key, array $facts, bool $stricter): ?array
    {
        $factBlock = '';
        foreach ($facts as $k => $v) $factBlock .= "- {$k}: {$v}\n";

        $system = HouseStyle::promptRules() . "\n\n"
            . "You are writing one building description for a BC real estate website. "
            . "Use ONLY the facts supplied. Do not state anything about pets, rentals, age "
            . "restrictions, parking, views or amenities that is not in the list. If a "
            . "detail is not listed, it is unknown and must not appear."
            . ($stricter ? "\n\nThe previous attempt broke the style rules. Follow them exactly." : '');

        $user = "Facts:\n{$factBlock}\n"
            . "Write as much as the facts support and no more — do NOT pad to reach a "
            . "length. Around " . max(70, min(160, count($facts) * 14)) . " words is right for this one.\n"
            . "Return strict JSON only: {\"tagline\": \"one line, under 20 words\", "
            . "\"description\": \"one paragraph\"}";

        try {
            $res = Http::timeout(90)->withHeaders([
                'x-api-key'         => $key,
                'anthropic-version' => '2023-06-01',
                'content-type'      => 'application/json',
            ])->post('https://api.anthropic.com/v1/messages', [
                'model'      => $this->option('model'),
                'max_tokens' => 900,
                'system'     => $system,
                'messages'   => [['role' => 'user', 'content' => $user]],
            ]);
        } catch (\Throwable $e) {
            Log::error('buildings:describe request failed: ' . $e->getMessage());
            return null;
        }

        if (! $res->successful()) {
            $this->error('    API ' . $res->status() . ': ' . mb_substr($res->body(), 0, 160));
            return null;
        }

        $text = $res->json('content.0.text') ?? '';
        if (preg_match('/\{.*\}/s', $text, $m)) $text = $m[0];
        $json = json_decode($text, true);
        if (! is_array($json) || empty($json['description']) || empty($json['tagline'])) return null;

        return [
            'description' => trim($json['description']),
            'tagline'     => trim($json['tagline']),
            'in'          => (int) ($res->json('usage.input_tokens') ?? 0),
            'out'         => (int) ($res->json('usage.output_tokens') ?? 0),
        ];
    }
}
