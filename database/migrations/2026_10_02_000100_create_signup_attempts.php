<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Every attempt to create an account, successful or not, and why it failed.
     *
     * Until now a failed signup left nothing behind but an access-log line reading
     * "422 118". Working out what that meant took byte-counting every possible
     * validation message against the response size — and the answer (the terms
     * checkbox) was not what anyone had assumed. That is not a workable way to find out
     * why people cannot sign up.
     *
     * Records only what the person actually SUBMITTED. Keystroke capture of a
     * half-typed email would be collecting personal data they never agreed to send;
     * pressing the button is consent to send it, and that is where this records.
     *
     * Email is kept because it is the one field that makes a failed attempt actionable
     * — an agent can follow up with someone who tried and could not finish. No phone,
     * no name, no IP: none of those make the failure easier to fix.
     */
    public function up(): void
    {
        Schema::create('signup_attempts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('agent_id')->nullable()->index();
            $table->string('agent_slug', 80)->nullable();
            $table->string('email', 191)->nullable()->index();
            // 'success' or the validation that stopped it: terms, phone_digits,
            // phone_format, email_taken, email_invalid, rate_limited, agent_missing.
            $table->string('reason', 40)->index();
            $table->unsignedSmallInteger('status_code')->default(422);
            $table->string('source', 40)->nullable();
            $table->timestamp('created_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('signup_attempts');
    }
};
