<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Development applications from municipal open data.
 *
 * "What is being built next door" changes whether someone buys, it is the first thing a
 * buyer asks an agent, and no national portal carries it. The city publishes it as
 * authoritative structured data, so unlike the places work there is nothing to verify
 * and nothing to hallucinate.
 *
 * Positions are stored as plain lat/long and queried by radius at render time rather
 * than pre-assigned to a neighbourhood: a subarea stamped at import goes stale the
 * moment a boundary or a building record changes, and the table is small enough that
 * distance is cheap.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('local_developments', function (Blueprint $table) {
            $table->id();
            $table->string('source', 40);                 // which city feed it came from
            $table->string('source_id', 60);              // the city's own project number
            $table->string('city', 80)->index();
            $table->string('title', 255)->nullable();
            $table->text('description')->nullable();
            $table->string('status', 60)->nullable()->index();
            $table->string('applicant', 160)->nullable();
            $table->string('address', 255)->nullable();
            $table->date('submitted_on')->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->string('source_url', 500)->nullable();
            // Rows the feed stops returning are withdrawn, not deleted, so a city
            // dropping a record for a day cannot silently erase local history.
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();

            $table->unique(['source', 'source_id']);
            $table->index(['latitude', 'longitude']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('local_developments');
    }
};
