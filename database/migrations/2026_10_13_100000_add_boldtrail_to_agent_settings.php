<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * BoldTrail (kvCORE) CRM integration, per-agent — same shape as the existing
 * FUB / GoHighLevel / Lofty columns.
 *
 * The token is a JWT and runs to ~700 characters, so it is TEXT rather than the
 * varchar(255) the other providers' keys use. No JSON column: this DB replicates
 * MySQL 5.7 -> MariaDB, where a native JSON column stops the replica with
 * "Error 1677: cannot be converted from type 'json' to type 'longtext'".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_settings', function (Blueprint $table) {
            if (! Schema::hasColumn('agent_settings', 'boldtrail_enabled')) {
                $table->boolean('boldtrail_enabled')->default(false);
            }
            if (! Schema::hasColumn('agent_settings', 'boldtrail_api_key')) {
                $table->text('boldtrail_api_key')->nullable();
            }
            if (! Schema::hasColumn('agent_settings', 'boldtrail_tag')) {
                // Tag applied to every lead from this site, e.g. "FFVH".
                $table->string('boldtrail_tag', 64)->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('agent_settings', function (Blueprint $table) {
            $table->dropColumn(['boldtrail_enabled', 'boldtrail_api_key', 'boldtrail_tag']);
        });
    }
};
