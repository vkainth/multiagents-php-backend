<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Password reset tokens for the Pixilink admin panel.
 *
 * There was no admin reset path at all: config/auth.php defined brokers for
 * 'users' and 'agents' only, so an admin who lost their password had no way
 * back in and a second admin account sat unused because they could not set one.
 *
 * Same shape as agent_password_reset_tokens and Laravel's own default, so the
 * standard broker drives it — which also means the token is stored hashed and
 * expiry is enforced by the framework rather than by hand.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('admin_password_reset_tokens')) {
            return;
        }

        Schema::create('admin_password_reset_tokens', function (Blueprint $table) {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_password_reset_tokens');
    }
};
