<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which form an engagement event belongs to.
 *
 * form_start and form_abandon were recorded with an agent slug but no form name, so a
 * sold-price unlock and a showing request were the same row. That is why "33 forms
 * started on Nav's site" could not answer the only question anyone actually asked -
 * how many people tried to book a viewing - and why a true zero went unnoticed for
 * four months.
 *
 * Nullable: every row written before today genuinely has no form name, and guessing one
 * would be worse than admitting it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sold_gate_events', function (Blueprint $table) {
            $table->string('form', 32)->nullable()->after('event_type');
            $table->index(['form', 'event_type', 'created_at'], 'idx_form_event_time');
        });
    }

    public function down(): void
    {
        Schema::table('sold_gate_events', function (Blueprint $table) {
            $table->dropIndex('idx_form_event_time');
            $table->dropColumn('form');
        });
    }
};
