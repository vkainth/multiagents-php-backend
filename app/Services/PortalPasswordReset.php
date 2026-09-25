<?php

namespace App\Services;

use App\Models\Agent;
use App\Models\AgentPortalUser;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Password reset for the agent portal, covering both account types.
 *
 * An agent's login lives on the `agents` row; a team member's lives on
 * `agent_portal_users`. They are looked up in that order — the same order the login
 * itself uses — so the two can never disagree about which account an address means.
 */
class PortalPasswordReset
{
    /** How long a link lives. Short: a reset is acted on within minutes, not days. */
    private const TTL_HOURS = 2;

    /** Per-address ceiling, so the form cannot be used to mail-bomb someone. */
    private const MAX_PER_WINDOW = 3;
    private const WINDOW_MINUTES = 15;

    /**
     * Send a reset link if the address belongs to anyone.
     *
     * Returns nothing useful on purpose. The caller answers the same way whether or not
     * an account exists: a form that says "no such account" is a free membership check
     * for anyone with a list of email addresses.
     */
    public function request(string $email, ?string $ip = null): void
    {
        $email = strtolower(trim($email));

        $subject = $this->findSubject($email);
        if (! $subject) {
            return;
        }

        [$type, $id, $agent, $name] = $subject;

        $recent = DB::table('portal_password_resets')
            ->where('email', $email)
            ->where('created_at', '>=', Carbon::now()->subMinutes(self::WINDOW_MINUTES))
            ->count();

        if ($recent >= self::MAX_PER_WINDOW) {
            Log::info("Portal reset throttled for {$email}");
            return;
        }

        $raw = Str::random(48);

        // Any earlier link stops working the moment a new one is issued: two live reset
        // links for one account is one more than anybody needs.
        DB::table('portal_password_resets')
            ->where('subject_type', $type)->where('subject_id', $id)
            ->whereNull('consumed_at')
            ->update(['consumed_at' => Carbon::now()]);

        DB::table('portal_password_resets')->insert([
            'subject_type' => $type,
            'subject_id'   => $id,
            'email'        => $email,
            'token_hash'   => hash('sha256', $raw),
            'expires_at'   => Carbon::now()->addHours(self::TTL_HOURS),
            'ip_hash'      => $ip ? hash('sha256', $ip) : null,
            'created_at'   => Carbon::now(),
            'updated_at'   => Carbon::now(),
        ]);

        $url = $agent->publicUrl('/agent-portal/reset-password?token=' . $raw);

        $body = "Hi {$name},\n\n"
            . "Here is the link to set a new password for the {$agent->name} portal:\n\n"
            . "{$url}\n\n"
            . "It is valid for " . self::TTL_HOURS . " hours and can be used once.\n\n"
            . "If you did not ask for this, you can ignore this email — your current\n"
            . "password still works and nobody can use the link without this message.\n\n"
            . config('invoicing.company_name', 'Pixilink Solutions') . "\n";

        try {
            Mail::raw($body, function ($m) use ($email, $name, $agent) {
                $m->to($email, $name)
                  ->from(config('mail.lead_from.address'), $agent->name)
                  ->subject('Set a new password for the ' . $agent->name . ' portal');
            });
        } catch (\Throwable $e) {
            Log::warning("Portal reset email failed for {$email}: " . $e->getMessage());
        }
    }

    /** The live reset row for a raw token, or null. */
    public function find(string $rawToken): ?object
    {
        $row = DB::table('portal_password_resets')
            ->where('token_hash', hash('sha256', $rawToken))
            ->whereNull('consumed_at')
            ->first();

        if (! $row || Carbon::parse($row->expires_at)->isPast()) {
            return null;
        }

        return $row;
    }

    /** Apply the new password and burn everything the old one could still reach. */
    public function apply(object $row, string $password): bool
    {
        if ($row->subject_type === 'agent') {
            $agent = Agent::find($row->subject_id);
            if (! $agent) return false;
            $agent->password = Hash::make($password);
            $agent->save();
        } else {
            $user = AgentPortalUser::find($row->subject_id);
            if (! $user) return false;
            $user->password    = Hash::make($password);
            $user->status      = $user->status === 'disabled' ? 'disabled' : 'active';
            $user->accepted_at = $user->accepted_at ?: Carbon::now();
            $user->invite_token_hash = null;
            $user->invite_expires_at = null;
            $user->save();
        }

        DB::table('portal_password_resets')->where('id', $row->id)->update([
            'consumed_at' => Carbon::now(),
            'updated_at'  => Carbon::now(),
        ]);

        // Someone resetting a password may be locking an intruder out. Leaving trusted
        // devices in place would let that intruder keep skipping the second factor, so
        // every remembered device for this account is revoked and has to prove itself
        // again by email.
        DB::table('trusted_devices')
            ->where('subject_type', $row->subject_type)
            ->where('subject_id', $row->subject_id)
            ->delete();

        // Any outstanding sign-in code is burned for the same reason.
        DB::table('login_codes')
            ->where('subject_type', $row->subject_type)
            ->where('subject_id', $row->subject_id)
            ->whereNull('consumed_at')
            ->update(['consumed_at' => Carbon::now()]);

        return true;
    }

    /** [subject_type, subject_id, Agent, display name] or null. */
    private function findSubject(string $email): ?array
    {
        $agent = Agent::with('settings')->where('email', $email)->where('status', 'active')->first();
        if ($agent) {
            return ['agent', $agent->id, $agent, $agent->name];
        }

        $user = AgentPortalUser::where('email', $email)->first();
        if ($user && $user->status !== 'disabled') {
            $agent = Agent::with('settings')->where('id', $user->agent_id)->where('status', 'active')->first();
            if ($agent) {
                return ['agent_user', $user->id, $agent, $user->name];
            }
        }

        return null;
    }
}
