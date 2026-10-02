<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Ask a model how many storeys a building has — and prove it is right before trusting it.
 *
 * Storeys is the field that unblocks the rest: construction follows from it (the agent's
 * own data says 2-4 storeys is 89-96% wood and 7+ is 92%+ concrete), and descriptions
 * need it to have enough material to write from. It exists in no data we hold.
 *
 * It is also checkable, which is why --verify exists and why it should be run first. The
 * command measures itself against buildings whose storey count is ALREADY recorded and
 * reports the hit rate. A previous attempt to derive storeys from suite numbers looked
 * reasonable and turned out to be right 51% of the time; it was only caught by running
 * exactly this test. Do not skip it.
 *
 * The prompt is written to make "unknown" cheap and guessing expensive. Filling 900 of
 * 1,446 confidently is worth more than filling all of them with a tail of quiet guesses,
 * because a wrong storey count propagates into the construction type, the description
 * and the schema.
 */
class BuildingsLookupLevels extends Command
{
    protected $signature = 'buildings:lookup-levels
        {--verify=0 : check against N buildings whose storeys are already known, write nothing}
        {--limit=25 : how many buildings to fill}
        {--model=claude-sonnet-5 : Anthropic model}
        {--no-search : disable web search (recall only — measured at 16% exact, do not use)}
        {--dry-run : look up and report, write nothing}';

    protected $description = 'Look up building storey counts, with a self-verification mode';

    private const USD_PER_M_IN  = 3.00;
    private const USD_PER_M_OUT = 15.00;
    // Anthropic bills web search separately, $10 per 1,000 searches.
    private const USD_PER_SEARCH = 0.01;

    private int $inTok = 0;
    private int $outTok = 0;
    private int $searches = 0;

    public function handle(): int
    {
        $key = env('ANTHROPIC_API_KEY');
        if (! $key) { $this->error('ANTHROPIC_API_KEY is not set.'); return self::FAILURE; }

        $b = DB::connection('mysql_mlsr');

        if ($n = (int) $this->option('verify')) {
            return $this->verify($b, $key, $n);
        }

        $rows = $b->table('buildings')->whereNull('deleted_at')
            ->where('import_source', 'discovery-auto')
            ->where(function ($q) { $q->whereNull('levels')->orWhere('levels', 0)->orWhere('levels', ''); })
            ->limit(max(1, (int) $this->option('limit')))
            ->get(['id', 'name', 'city', 'subarea', 'strata_no', 'yearbuilt',
                   'street_no', 'street_name', 'street_type', 'units_in_development']);

        $dry = (bool) $this->option('dry-run');
        $this->info(($dry ? '[dry run] ' : '') . "Looking up storeys for {$rows->count()} building(s)");

        $filled = 0; $unknown = 0;
        foreach ($rows as $row) {
            $ans = $this->askOne($key, $row);
            if ($ans === null) {
                $unknown++;
                $this->line('  ' . ($row->name ?: $row->strata_no) . ' — unknown');
                continue;
            }
            $this->line('  ' . ($row->name ?: $row->strata_no) . ' (' . $row->city . ') -> ' . $ans . ' storeys');
            if (! $dry) {
                $b->table('buildings')->where('id', $row->id)->update(['levels' => $ans, 'updated' => now()]);
            }
            $filled++;
        }

        $this->info(sprintf('%s%d filled, %d unknown — %s', $dry ? '[dry run] ' : '', $filled, $unknown, $this->costLine()));
        return self::SUCCESS;
    }

    /** Measure the model against storey counts we already know. */
    private function verify($b, string $key, int $n): int
    {
        $rows = $b->table('buildings')->whereNull('deleted_at')
            ->whereNotNull('levels')->where('levels', '>', 0)
            ->whereNotNull('name')->where('name', '!=', '')
            ->inRandomOrder()->limit($n)
            ->get(['id', 'name', 'city', 'subarea', 'strata_no', 'yearbuilt',
                   'street_no', 'street_name', 'street_type', 'units_in_development', 'levels']);

        $this->info("Verifying against {$rows->count()} buildings with a known storey count");

        $exact = 0; $within1 = 0; $answered = 0; $unknown = 0; $misses = [];
        foreach ($rows as $row) {
            $ans = $this->askOne($key, $row);
            if ($ans === null) { $unknown++; continue; }
            $answered++;
            $diff = abs($ans - (int) $row->levels);
            if ($diff === 0) $exact++;
            if ($diff <= 1) $within1++;
            if ($diff > 1) $misses[] = sprintf('%s (%s): said %d, recorded %d', $row->name, $row->city, $ans, $row->levels);
        }

        $this->line('');
        $this->info(sprintf('  answered %d of %d (declined %d)', $answered, $rows->count(), $unknown));
        if ($answered) {
            $this->info(sprintf('  exact      %d/%d  (%.0f%%)', $exact, $answered, $exact / $answered * 100));
            $this->info(sprintf('  within +/-1 %d/%d  (%.0f%%)', $within1, $answered, $within1 / $answered * 100));
        }
        foreach (array_slice($misses, 0, 8) as $m) $this->line('    miss: ' . $m);
        $this->info('  ' . $this->costLine());
        $this->line('');
        $this->warn('  Roll out only if the exact rate is high. A wrong storey count propagates');
        $this->warn('  into construction type, the description and the schema.');

        return self::SUCCESS;
    }

    private function askOne(string $key, object $row): ?int
    {
        $address = trim(implode(' ', array_filter([$row->street_no, $row->street_name, $row->street_type])));
        $facts = array_filter([
            'Building name' => $row->name,
            'Address'       => $address,
            'City'          => $row->city . ', British Columbia',
            'Neighbourhood' => $row->subarea,
            'Strata plan'   => $row->strata_no,
            'Year built'    => $row->yearbuilt,
            'Suites'        => $row->units_in_development,
        ], fn ($v) => trim((string) $v) !== '');

        $block = '';
        foreach ($facts as $k => $v) $block .= "- {$k}: {$v}\n";

        // Search, do not recall. Asked from memory this model answered 0 of 25, and when
        // pushed to estimate anyway it was exactly right 16% of the time — it was
        // inferring storeys from the suite count, which is the one thing it was told not
        // to do. With search it reads a listing or strata record instead.
        $system = "You find how many storeys a specific British Columbia strata building has.\n"
            . "Search the web. Do not answer from memory and do not estimate from the suite "
            . "count, the year or the name.\n"
            . "Only answer if a source clearly describes THIS building — the address and, "
            . "where given, the building name must match what you find. If the sources "
            . "disagree, or describe a different building at that address, answer null.\n"
            . "null is the correct and expected answer whenever you are not certain. It costs "
            . "nothing; a wrong number is published as fact and sets the building's "
            . "construction type and description.\n"
            . 'Reply with strict JSON only: {"storeys": <integer or null>, "source": "<url or null>"}';

        try {
            $res = Http::timeout(60)->withHeaders([
                'x-api-key' => $key, 'anthropic-version' => '2023-06-01', 'content-type' => 'application/json',
            ])->post('https://api.anthropic.com/v1/messages', [
                'model' => $this->option('model'),
                'max_tokens' => 900,
                'system' => $system,
                'messages' => [['role' => 'user', 'content' => "Building:\n{$block}"]],
            ] + ($this->option('no-search') ? [] : [
                'tools' => [['type' => 'web_search_20250305', 'name' => 'web_search', 'max_uses' => 3]],
            ]));
        } catch (\Throwable $e) {
            return null;
        }
        if (! $res->successful()) { $this->error('    API ' . $res->status()); return null; }

        $this->inTok    += (int) ($res->json('usage.input_tokens') ?? 0);
        $this->outTok   += (int) ($res->json('usage.output_tokens') ?? 0);
        $this->searches += (int) ($res->json('usage.server_tool_use.web_search_requests') ?? 0);

        // With search enabled the answer is in the LAST text block, after the running
        // commentary about what was found; content.0.text is the narration, not the JSON.
        $text = '';
        foreach ((array) $res->json('content') as $c) {
            if (($c['type'] ?? '') === 'text') $text = $c['text'];
        }
        if (preg_match('/\{[^{}]*"storeys"[^{}]*\}/s', $text, $m)) $text = $m[0];
        $json = json_decode($text, true);
        $v = $json['storeys'] ?? null;
        if (! is_numeric($v)) return null;
        $v = (int) $v;
        return ($v >= 1 && $v <= 80) ? $v : null;
    }

    private function costLine(): string
    {
        $cost = $this->inTok / 1_000_000 * self::USD_PER_M_IN
              + $this->outTok / 1_000_000 * self::USD_PER_M_OUT
              + $this->searches * self::USD_PER_SEARCH;
        return sprintf('%s in / %s out tokens, %d searches, about $%.2f',
            number_format($this->inTok), number_format($this->outTok), $this->searches, $cost);
    }
}
