<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Which sites get SEO/optimization work.
     *
     * Three sites are the product being invested in — findfraservalleyhomes.com,
     * suburbia.ca and Saeed's Burnaby site. shareneshuster.com is a generic build and is
     * explicitly out of scope: its data is not curated to the same standard (its
     * /neighbourhoods returns 87 areas across Surrey AND Vancouver for a Vancouver
     * westside agent), so anything generated from it would be wrong at scale.
     *
     * A column rather than a list in code, because the distinction is about the account,
     * not about any one script — the next generator or audit should be able to ask the
     * same question without someone remembering to copy a denylist.
     *
     * Defaults to true so an agent is managed unless deliberately marked otherwise;
     * nothing silently opts out by being new.
     */
    public function up(): void
    {
        Schema::table('agents', function (Blueprint $table) {
            $table->boolean('seo_managed')->default(true)->after('status');
        });

        // shareneshuster.com — generic build, left alone unless named explicitly.
        \Illuminate\Support\Facades\DB::table('agents')->where('slug', 'sharene')->update(['seo_managed' => false]);
    }

    public function down(): void
    {
        Schema::table('agents', function (Blueprint $table) {
            $table->dropColumn('seo_managed');
        });
    }
};
