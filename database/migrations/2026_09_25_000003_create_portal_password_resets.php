<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Self-serve password reset for both kinds of portal login.
 *
 * A separate table rather than token columns on `agents` and `agent_portal_users`:
 * the subject_type/subject_id shape already used by login_codes and trusted_devices
 * covers both account types with one code path, and it keeps reset state off the core
 * agents table, which the rest of the platform reads constantly.
 *
 * Doubles as "create a password": an agent who has one they cannot remember and a team
 * member who never had one need exactly the same thing.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('portal_password_resets', function (Blueprint $table) {
            $table->id();
            $table->string('subject_type', 16);          // agent | agent_user
            $table->unsignedBigInteger('subject_id');
            $table->string('email', 160);
            // Hash only. A reset link is a credential; a database read must not be enough
            // to take over an account.
            $table->string('token_hash', 64)->unique();
            $table->dateTime('expires_at');
            $table->timestamp('consumed_at')->nullable();
            $table->string('ip_hash', 64)->nullable();
            $table->timestamps();

            $table->index(['subject_type', 'subject_id']);
            $table->index('email');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('portal_password_resets');
    }
};
