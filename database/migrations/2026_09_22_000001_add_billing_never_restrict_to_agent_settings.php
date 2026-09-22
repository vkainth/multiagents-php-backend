<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-site opt-out from the final dunning step.
 *
 * Restriction (leads withheld, admin read-only) is the only leverage the billing run
 * has, but it is a commercial decision, not a technical one: Randy was told he would
 * keep receiving reminders and would NOT lose his leads while an invoice is outstanding.
 * Encoding that as a flag keeps the promise where the code can see it, instead of
 * relying on someone remembering not to let the cron reach day eight.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_settings', function (Blueprint $table) {
            $table->boolean('billing_never_restrict')->default(false)->after('billing_restricted_at');
        });
    }

    public function down(): void
    {
        Schema::table('agent_settings', function (Blueprint $table) {
            $table->dropColumn('billing_never_restrict');
        });
    }
};
