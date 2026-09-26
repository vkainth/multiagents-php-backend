<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * An agent's take on a building belongs to that agent.
 *
 * The table was keyed on building_id alone and read the same way, so the first agent to
 * write a note on a building owned it for every site that shows that building. The four
 * existing rows are White Rock highrises, which only Randy covers today - but Metro
 * Vancouver territories overlap the moment a fourth agent is added, and the whole point
 * of this feature is that the words are the agent's own. A shared take is worse than no
 * take: it puts one realtor's opinion in another's mouth.
 *
 * Existing rows are attributed to agent 1, whose territory (South Surrey / White Rock)
 * is the only one covering those four buildings.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('building_agent_takes', 'agent_id')) {
            DB::statement('ALTER TABLE building_agent_takes ADD COLUMN agent_id BIGINT UNSIGNED NULL AFTER building_id');
        }

        DB::table('building_agent_takes')->whereNull('agent_id')->update(['agent_id' => 1]);

        // The old unique key allowed exactly one take per building across the platform.
        try {
            DB::statement('ALTER TABLE building_agent_takes DROP INDEX building_agent_takes_building_id_unique');
        } catch (\Throwable $e) {
            // Already gone on a re-run.
        }

        try {
            DB::statement('ALTER TABLE building_agent_takes ADD UNIQUE KEY bat_building_agent_unique (building_id, agent_id)');
        } catch (\Throwable $e) {
            // Already present on a re-run.
        }
    }

    public function down(): void
    {
        try {
            DB::statement('ALTER TABLE building_agent_takes DROP INDEX bat_building_agent_unique');
        } catch (\Throwable $e) {}

        if (Schema::hasColumn('building_agent_takes', 'agent_id')) {
            DB::statement('ALTER TABLE building_agent_takes DROP COLUMN agent_id');
        }
    }
};
