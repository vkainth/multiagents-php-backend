<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AgentSettings extends Model
{
    protected $fillable = [
        'agent_id', 'custom_domain', 'notification_email', 'notification_email_cc', 'notification_phone',
        'featured_listing_ids', 'social_links', 'ga4_id', 'fb_pixel_id',
        'fub_enabled', 'fub_api_key', 'ghl_enabled', 'ghl_api_key', 'ghl_location_id', 'ghl_source_label', 'lofty_enabled', 'lofty_api_key', 'lead_routing', 'intro_video_url',
        'google_place_id', 'seo_noindex', 'subarea_whitelist',
        'notification_prefs', 'hero_stats', 'favicon_url', 'guide_name',
        'achievements', 'co_agent_achievements',
        'stripe_customer_id', 'stripe_subscription_id',
        'billing_tier', 'billing_status', 'next_billing_date', 'last_payment_at', 'billing_failed_at',
        'licensed_since', 'languages', 'faqs_json', 'disable_sticky_bar', 'site_config', 'team_name',
    ];

    /**
     * How long a billing pause lasts before charging resumes on its own.
     *
     * The cap is the policy, not a per-site choice: a pause is a 30-day delay, and the
     * only way to extend one is to pause again deliberately. Nothing has to run to end
     * it — the window simply stops applying, so a forgotten cron cannot leave a client
     * uncharged indefinitely.
     */
    public const BILLING_PAUSE_DAYS = 30;

    /** True while card charging is paused for this site. */
    public function billingPauseActive(): bool
    {
        return $this->billingPauseEndsAt()?->isFuture() ?? false;
    }

    /** When the current pause lapses, or null if the site is not paused. */
    public function billingPauseEndsAt(): ?\Illuminate\Support\Carbon
    {
        if (! $this->billing_paused_at) {
            return null;
        }

        return \Illuminate\Support\Carbon::parse($this->billing_paused_at)
            ->addDays(self::BILLING_PAUSE_DAYS);
    }

    protected function casts(): array
    {
        return [
            'billing_paused_at'    => 'datetime',
            'featured_listing_ids' => 'array',
            'social_links'         => 'array',
            'lead_routing'         => 'array',
            'subarea_whitelist'    => 'array',
            'notification_prefs'   => 'array',
            'fub_enabled'          => 'boolean',
            'ghl_enabled'          => 'boolean',
            'lofty_enabled'        => 'boolean',
            // CRM API keys are deliberately NOT cast 'encrypted'. Every stored key is
            // already plaintext (agent 1 ghl 40 chars, agent 2 lofty 171 chars - neither
            // is a Laravel envelope, neither decrypts), and the cast made the code lie
            // about that in two harmful ways:
            //   1. reading $settings->lofty_api_key threw DecryptException, which is why
            //      AdminInternalController:541 had to reach for getRawOriginal().
            //   2. the admin UI assigns through the model (AdminInternalController:381,
            //      387), so the NEXT key typed in would have been encrypted while the
            //      existing ones stayed plaintext - and pushToGoHighLevel does not
            //      decrypt at all, so GHL would have silently stopped authenticating.
            // Storage is plaintext by decision; the reads below tolerate either form.
            'seo_noindex'          => 'boolean',
            'disable_sticky_bar'   => 'boolean',
        ];
    }

    /**
     * Returns the effective lead routing, defaulting w1/w2/w3 to notification_email
     * when lead_routing is null or individual week slots are absent.
     */
    public function effectiveLeadRouting(): array
    {
        $default = $this->notification_email;
        $stored  = $this->lead_routing ?? [];

        return [
            'w1_email' => $stored['w1_email'] ?? $default,
            'w2_email' => $stored['w2_email'] ?? $default,
            'w3_email' => $stored['w3_email'] ?? $default,
        ];
    }

    /**
     * Check whether a given channel (email|sms) is enabled for a lead type.
     *
     * Defaults: email = true for all types, sms = false for all types.
     */
    public function getNotifPref(string $type, string $channel): bool
    {
        $prefs = $this->notification_prefs ?? [];

        if (!isset($prefs[$type][$channel])) {
            return $channel === 'email';
        }

        return (bool) $prefs[$type][$channel];
    }

    /**
     * Returns the override email for a lead type if set, otherwise null.
     * Callers should fall back to effectiveLeadRouting() or notification_email.
     */
    public function getNotifEmailOverride(string $type): ?string
    {
        $prefs = $this->notification_prefs ?? [];
        $override = $prefs[$type]['email_override'] ?? '';

        return (is_string($override) && trim($override) !== '') ? trim($override) : null;
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }

    /**
     * Extra recipients for LEAD notification mail, as a CC list.
     *
     * Separate from notification_email on purpose — that field doubles as the Stripe
     * customer email and the invoice bill-to, so it has to stay a single address.
     * This one is lead-mail only and may hold several, comma separated.
     */
    public function leadNotificationCc(): array
    {
        $raw = trim((string) ($this->notification_email_cc ?? ''));
        if ($raw === '') return [];
        $out = [];
        foreach (preg_split('/[,;\s]+/', $raw, -1, PREG_SPLIT_NO_EMPTY) as $e) {
            $e = trim($e);
            if (filter_var($e, FILTER_VALIDATE_EMAIL)) $out[] = $e;
        }
        // Never CC the primary — Laravel would address the same mailbox twice.
        $primary = strtolower(trim((string) $this->notification_email));
        return array_values(array_unique(array_filter($out, fn($e) => strtolower($e) !== $primary)));
    }
}
