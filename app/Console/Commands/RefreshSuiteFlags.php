<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Keeps bccondosandhomes.mlsr_suite_flags in sync with pixilink_mlsr.mlsr_listings_master,
 * storing ONLY Active listings. Ported from the loose ~/refresh_suite_flags.php (v2), which
 * had its DB login hardcoded; it now uses the mysql_suite_flags connection (env
 * SUITE_FLAGS_DB_*, defaulting to the main DB_* login). Queries are unchanged.
 *
 * Incremental (default): rows modified in the last 121 minutes —
 *   1. DELETE flags for listings that became non-Active (Sold / Expired / ...)
 *   2. UPSERT flags for listings still Active.
 * --full: truncate, then rebuild every Active row in 50k batches.
 */
class RefreshSuiteFlags extends Command
{
    protected $signature   = 'suite-flags:refresh {--full : Truncate and rebuild every Active row}';
    protected $description = 'Sync bccondosandhomes.mlsr_suite_flags from pixilink_mlsr.mlsr_listings_master';

    private const SELECT_FLAGS = "
        sysid,
        CASE WHEN
            CAST(kitchens AS UNSIGNED) >= 2
            OR LOWER(basement) LIKE '%separate entry%'
            OR LOWER(basement) LIKE '%exterior entry%'
        THEN 1 ELSE 0 END AS has_suite,
        CASE WHEN
            LOWER(remarks) LIKE '%coach home%'
            OR LOWER(remarks) LIKE '%carriage house%'
            OR LOWER(remarks) LIKE '%coach house%'
        THEN 1 ELSE 0 END AS has_coach_home,
        CASE WHEN
            LOWER(remarks) LIKE '%laneway house%'
            OR LOWER(remarks) LIKE '%laneway home%'
        THEN 1 ELSE 0 END AS has_laneway,
        CASE WHEN
            LOWER(remarks) LIKE '%legal suite%'
        THEN 1 ELSE 0 END AS has_legal_suite
    ";

    private const UPSERT_COLS = "
        ON DUPLICATE KEY UPDATE
            has_suite        = VALUES(has_suite),
            has_coach_home   = VALUES(has_coach_home),
            has_laneway      = VALUES(has_laneway),
            has_legal_suite  = VALUES(has_legal_suite)
    ";

    public function handle(): int
    {
        $db = DB::connection('mysql_suite_flags');
        $start = microtime(true);

        $insertHead = "
            INSERT INTO bccondosandhomes.mlsr_suite_flags
                (sysid, has_suite, has_coach_home, has_laneway, has_legal_suite)
            SELECT " . self::SELECT_FLAGS . "
            FROM pixilink_mlsr.mlsr_listings_master
        ";

        if ($this->option('full')) {
            $this->line('Full rebuild mode (Active-only)...');
            $db->unprepared('TRUNCATE TABLE bccondosandhomes.mlsr_suite_flags');
            $this->line('Table truncated.');

            $total = (int) $db->scalar("SELECT COUNT(*) FROM pixilink_mlsr.mlsr_listings_master WHERE status = 'Active'");
            $batchSize = 50000;
            $upserted = 0;
            $this->line("Total Active MLS rows: $total");

            for ($offset = 0; $offset < $total; $offset += $batchSize) {
                $rows = $db->affectingStatement("$insertHead WHERE status = 'Active' ORDER BY sysid LIMIT $batchSize OFFSET $offset " . self::UPSERT_COLS);
                $upserted += $rows;
                $this->line('  processed ' . min($offset + $batchSize, $total) . " / $total (affected $rows)");
            }
            $this->line("Full rebuild done — total affected: $upserted");
        } else {
            // 121-min window = safe buffer over the 2-hour schedule (skipped runs, clock drift).
            $window = 'NOW() - INTERVAL 121 MINUTE';

            $deleted = $db->affectingStatement("
                DELETE sf FROM bccondosandhomes.mlsr_suite_flags sf
                INNER JOIN pixilink_mlsr.mlsr_listings_master m ON m.sysid = sf.sysid
                WHERE (m.last_modified >= $window OR m.updated >= $window)
                  AND m.status != 'Active'
            ");
            $this->line("Incremental: deleted $deleted non-Active flag rows");

            $upserted = $db->affectingStatement("
                $insertHead
                WHERE status = 'Active'
                  AND (last_modified >= $window OR updated >= $window)
                " . self::UPSERT_COLS);
            $this->line("Incremental: upserted $upserted Active rows");
        }

        $this->line('Done in ' . round(microtime(true) - $start, 2) . 's');
        return self::SUCCESS;
    }
}
