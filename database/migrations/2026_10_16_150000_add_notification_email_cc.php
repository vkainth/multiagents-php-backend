<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Secondary address for LEAD notifications only.
 *
 * Deliberately a new column rather than making notification_email multi-value: that field
 * is also the Stripe customer email and the invoice "bill to" (StripeBilling,
 * InvoiceService, BillingController), and a comma-separated value there would break
 * billing. Keeping it single-valued leaves those paths untouched.
 *
 * Comma-separated so an agent can add more than one later.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_settings', function (Blueprint $table) {
            if (! Schema::hasColumn('agent_settings', 'notification_email_cc')) {
                $table->string('notification_email_cc', 255)->nullable()->after('notification_email');
            }
        });
    }

    public function down(): void
    {
        Schema::table('agent_settings', function (Blueprint $table) {
            $table->dropColumn('notification_email_cc');
        });
    }
};
