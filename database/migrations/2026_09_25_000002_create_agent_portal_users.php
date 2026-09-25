<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-person logins for an agent's own team.
 *
 * Until now there were exactly two ways in and neither fits a realtor with staff:
 * the `admins` table, which has no agent scoping at all and would have shown Randy's
 * team every other brokerage's leads and invoices; and the single credential on the
 * `agents` row, which the whole office would have had to share - no audit trail, and
 * one password change locks everyone out.
 *
 * A row here is scoped to one agent by construction. There is no column that could
 * widen it, which is the point: the scope cannot be got wrong by a later query.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_portal_users', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('agent_id')->index();
            $table->string('name', 120);
            $table->string('email', 160)->unique();
            // Null until they accept the invite and choose one. Nullable rather than a
            // random hash nobody knows, so "has never set a password" is a state the
            // code can see rather than infer.
            $table->string('password', 255)->nullable();
            $table->string('status', 16)->default('invited');   // invited | active | disabled
            // Hash, never the token itself: an invite link grants account access, so a
            // database read must not be enough to use one.
            $table->string('invite_token_hash', 64)->nullable()->index();
            $table->dateTime('invite_expires_at')->nullable();
            $table->timestamp('invited_at')->nullable();
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('last_login_at')->nullable();
            $table->string('created_by', 160)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_portal_users');
    }
};
