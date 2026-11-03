<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 | Agent-defined navigation.
 |
 | AgentNav.tsx has carried two hardcoded arrays (BASE_NAV_LINKS and
 | SHOWCASE_NAV_LINKS) with no dropdown support at all. That cannot express what
 | the sites being migrated actually have: Tara Shave's entire menu is two
 | dropdowns of Vancouver neighbourhoods, which is the organising idea of her
 | site, and all 105 active sites carry a nav definition in pixilink_360.menus.
 |
 | Shape mirrors the legacy model in Site::createMenu() so the import is a
 | straight translation:
 |   label  -> non-clickable dropdown parent (href null)
 |   custom -> arbitrary URL
 |   page   -> internal page
 |   mls    -> saved search, resolved to its new path at import time
 |
 | Deliberately relational rather than a JSON blob: the replication rule in
 | CLAUDE.md forbids native JSON columns, and rows are far easier to reorder
 | from an admin screen later.
 |
 | SAFETY PROPERTY: an agent with no rows here renders exactly the preset array
 | it renders today. Nothing changes for an existing site until rows exist.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_nav_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('agent_id');
            $table->unsignedBigInteger('parent_id')->nullable();
            $table->string('label', 120);
            // null for a 'label' item: a heading that opens a dropdown but goes nowhere.
            $table->string('href', 500)->nullable();
            $table->string('item_type', 16)->default('custom');  // label|custom|page|mls
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('visible')->default(true);
            $table->timestamps();

            $table->index(['agent_id', 'parent_id', 'sort_order'], 'idx_agent_nav_tree');
            $table->foreign('agent_id')->references('id')->on('agents')->cascadeOnDelete();
            $table->foreign('parent_id')->references('id')->on('agent_nav_items')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_nav_items');
    }
};
