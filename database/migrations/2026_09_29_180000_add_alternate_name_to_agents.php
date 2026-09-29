<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The name an agent is publicly known by, when it differs from the one on their
     * licence. Neb Yidegiligne's BCFSA record reads Legal Name "Nebiyou Yidegiligne",
     * Known As "Neb Yidegiligne", and the site only ever said "Neb" — so Google was
     * treating the short form and every external source using the legal name as two
     * different people. Emitting both, with the alias as schema.org alternateName,
     * is what tells a search engine they are one entity.
     *
     * Per-agent and nullable on purpose: an alias hardcoded in shared code would show
     * up on every other agent's site, which is the exact class of bug the empty-getter
     * work in August was cleaning up.
     */
    public function up(): void
    {
        Schema::table('agents', function (Blueprint $table) {
            $table->string('alternate_name', 120)->nullable()->after('name');
        });
    }

    public function down(): void
    {
        Schema::table('agents', function (Blueprint $table) {
            $table->dropColumn('alternate_name');
        });
    }
};
