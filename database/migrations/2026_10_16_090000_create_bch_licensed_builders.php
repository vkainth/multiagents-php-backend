<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * BC Housing Licensed Residential Builders — public registry snapshot.
 *
 * Source: newhomesregistry.bchousing.org, the public registry BC Housing publishes so
 * consumers can verify a builder's licence. Business licensing data, not private records.
 *
 * Snapshot, not a live feed: licences expire and change status, so every row carries
 * fetched_at and the search facets it came from. Re-running the collector upserts on
 * licence_no.
 *
 * No JSON column — this DB replicates MySQL 5.7 -> MariaDB, where a native JSON column
 * stops the replica with "Error 1677: cannot be converted from type 'json' to type
 * 'longtext'". Everything here is a plain scalar column anyway.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('bch_licensed_builders')) return;

        Schema::create('bch_licensed_builders', function (Blueprint $table) {
            $table->id();
            $table->string('licence_no', 16)->unique();
            $table->string('company', 255)->nullable();
            $table->string('incorporation', 64)->nullable();
            $table->string('licence_type', 128)->nullable();
            $table->string('status', 64)->nullable();
            $table->string('status_detail', 64)->nullable();
            // Registry prints dates as "2027/May/31"; kept verbatim alongside a parsed date
            // so a bad parse can never silently corrupt the source value.
            $table->string('expiry_date_raw', 32)->nullable();
            $table->date('expiry_date')->nullable();
            $table->string('closed_date_raw', 32)->nullable();
            $table->text('responsible')->nullable();
            $table->string('address', 255)->nullable();
            $table->string('city', 96)->nullable();
            $table->string('province', 64)->nullable();
            $table->string('postal', 16)->nullable();
            $table->string('phone', 32)->nullable();
            $table->string('fax', 32)->nullable();
            $table->string('phone_alt', 32)->nullable();
            $table->string('website', 255)->nullable();
            $table->string('email', 191)->nullable();
            // Which search produced this row, so partial pulls stay self-describing.
            $table->string('source_city', 96)->nullable();
            $table->string('source_licence_type', 128)->nullable();
            $table->timestamp('fetched_at')->nullable();
            $table->timestamps();

            $table->index('company');
            $table->index('city');
            $table->index('status');
            $table->index('expiry_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bch_licensed_builders');
    }
};
