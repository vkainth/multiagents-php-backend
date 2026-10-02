<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Stop charging a client's card without stopping the accounting.
     *
     * Distinct from billing_never_restrict, which keeps charging and chasing and only
     * declines to cut the site off. This is the other half: the invoice is still built,
     * finalised and numbered so the balance accrues and the period is on record, but the
     * card is never touched and the unpaid-invoice chase skips the site entirely.
     *
     * Chasing is included deliberately. Retrying the card and eventually withholding
     * leads over an invoice we chose not to collect would be penalising a client for a
     * decision that was ours.
     *
     * A timestamp rather than a boolean so the admin can show WHEN a pause began —
     * "paused" with no date invites the question immediately.
     */
    public function up(): void
    {
        Schema::table('agent_settings', function (Blueprint $table) {
            $table->timestamp('billing_paused_at')->nullable()->after('billing_never_restrict');
        });
    }

    public function down(): void
    {
        Schema::table('agent_settings', function (Blueprint $table) {
            $table->dropColumn('billing_paused_at');
        });
    }
};
