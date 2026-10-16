<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * agent_lead_sms_log.agent_lead_id must be nullable.
 *
 * Lead SMS alerts fire from paths that do not have the agent_leads row id to hand — the
 * registration flow inserts the lead and moves on without reading the id back. With the
 * column NOT NULL the log insert threw AFTER the text had already gone out, so the message
 * was delivered but never recorded, and the exception was invisible because this install
 * runs LOG_LEVEL=error and the handler logs at warning.
 *
 * Raw ALTER rather than doctrine/dbal change(), which is not installed.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('agent_lead_sms_log')) return;
        DB::statement('ALTER TABLE `agent_lead_sms_log` MODIFY `agent_lead_id` BIGINT UNSIGNED NULL');
    }

    public function down(): void
    {
        if (! Schema::hasTable('agent_lead_sms_log')) return;
        DB::statement('ALTER TABLE `agent_lead_sms_log` MODIFY `agent_lead_id` BIGINT UNSIGNED NOT NULL');
    }
};
