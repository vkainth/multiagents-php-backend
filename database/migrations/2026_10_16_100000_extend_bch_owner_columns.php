<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Extend owner columns from 10 to 20.
 *
 * The 10-column guess was based on the first 197 records (max 6). The full Surrey pull of
 * 1,585 contains a company with 16 people responsible, so 10 truncated it. Twenty is sized
 * off the real distribution with room to spare: 1-6 owners covers 1,583 of 1,585, with
 * single outliers at 9 and 16.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bch_licensed_builders', function (Blueprint $table) {
            for ($i = 11; $i <= 20; $i++) {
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
            $cols = [];
            for ($i = 11; $i <= 20; $i++) $cols[] = "owner_$i";
            $table->dropColumn($cols);
        });
    }
};
