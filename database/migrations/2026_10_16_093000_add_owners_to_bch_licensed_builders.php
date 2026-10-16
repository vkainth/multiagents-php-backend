<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Split the registry's "Person responsible for the company" into individual owners.
 *
 * The registry renders it as one string in three shapes:
 *   "Gurpreet Bassi"                                        1 owner
 *   "Harjit Sandhu and  Kiranpreet Nagra"                   2, joined by "and"
 *   "Amrik Sahota, Mohammad Hakkak, X and  Y"               3+, commas then a final "and"
 * Measured over the first 197 records: 1-6 owners, median 2. Ten columns is deliberate
 * headroom — the raw string is kept regardless, so an unexpectedly long list is never lost,
 * only un-split.
 *
 * Flat columns rather than a child table because the deliverable is a spreadsheet; a join
 * would have to be flattened again on export.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bch_licensed_builders', function (Blueprint $table) {
            if (! Schema::hasColumn('bch_licensed_builders', 'owner_count')) {
                $table->unsignedTinyInteger('owner_count')->default(0)->after('responsible');
            }
            for ($i = 1; $i <= 10; $i++) {
                $col = "owner_$i";
                if (! Schema::hasColumn('bch_licensed_builders', $col)) {
                    $table->string($col, 128)->nullable();
                }
            }
        });
    }

    public function down(): void
    {
        Schema::table('bch_licensed_builders', function (Blueprint $table) {
            $cols = ['owner_count'];
            for ($i = 1; $i <= 10; $i++) $cols[] = "owner_$i";
            $table->dropColumn($cols);
        });
    }
};
