<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 | Saved MLS searches, ported from pixilink_360.mls_query.
 |
 | Each legacy row holds a raw WHERE fragment that was appended to a SELECT
 | against the old MLS schema. 731 of them exist across the 105 active sites.
 | They are translated ONCE here — column names, property-type values, quoting —
 | rather than re-parsed per request, so a mistranslation is a reviewable row
 | rather than a runtime surprise.
 |
 | source_query keeps the original verbatim. When a search returns something
 | unexpected, the question "what did the agent actually ask for" has an answer
 | that does not depend on trusting the translator.
 |
 | status records the import verdict so a site can be shipped with its working
 | searches while the rest stay visible rather than silently vanishing.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_saved_searches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('agent_id');
            $table->string('label', 160);
            $table->string('slug', 160);

            // Translated predicate, safe to use as a WHERE fragment against
            // bridge_vancouver. Null when the search could not be translated.
            $table->text('predicate')->nullable();

            // The legacy clause, verbatim. Never executed — kept for audit.
            $table->text('source_query')->nullable();

            // ok      — translated and returns listings
            // empty   — translated, runs, legitimately returns nothing today
            // dropped — could not be translated (unmapped column, other province)
            $table->string('status', 16)->default('ok');
            $table->string('drop_reason', 160)->nullable();

            // Result count at import, so a later zero is distinguishable from
            // a search that was always empty.
            $table->unsignedInteger('result_count')->nullable();

            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('visible')->default(true);
            $table->timestamps();

            $table->unique(['agent_id', 'slug'], 'uniq_agent_search_slug');
            $table->index(['agent_id', 'status', 'sort_order'], 'idx_agent_search');
            $table->foreign('agent_id')->references('id')->on('agents')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_saved_searches');
    }
};
