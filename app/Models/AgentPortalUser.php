<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * One person on an agent's team, with their own login to that agent's portal only.
 *
 * Scope is structural: every row belongs to exactly one agent_id and nothing here can
 * widen it. See the migration for why neither of the two existing login tables would do.
 */
class AgentPortalUser extends Model
{
    protected $guarded = [];

    protected $hidden = ['password', 'invite_token_hash'];

    protected function casts(): array
    {
        return [
            'invite_expires_at' => 'datetime',
            'invited_at'        => 'datetime',
            'accepted_at'       => 'datetime',
            'last_login_at'     => 'datetime',
        ];
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class, 'agent_id');
    }

    public function isActive(): bool
    {
        return $this->status === 'active' && $this->password !== null;
    }

    /**
     * Mint an invite token and return the RAW value — the only moment it exists in
     * readable form. Only its hash is stored, so a database read cannot be turned into
     * account access.
     */
    public function issueInvite(int $validDays = 7): string
    {
        $raw = Str::random(48);

        $this->invite_token_hash = hash('sha256', $raw);
        $this->invite_expires_at = Carbon::now()->addDays($validDays);
        $this->invited_at        = Carbon::now();
        $this->status            = $this->password ? $this->status : 'invited';
        $this->save();

        return $raw;
    }

    /** The user this raw invite token belongs to, if it is still valid. */
    public static function findByInvite(string $rawToken): ?self
    {
        $user = static::where('invite_token_hash', hash('sha256', $rawToken))->first();

        if (! $user || ! $user->invite_expires_at || $user->invite_expires_at->isPast()) {
            return null;
        }

        return $user;
    }

    /** Accepting an invite both sets the password and burns the token. */
    public function acceptInvite(string $password): void
    {
        $this->password          = Hash::make($password);
        $this->status            = 'active';
        $this->accepted_at       = Carbon::now();
        $this->invite_token_hash = null;
        $this->invite_expires_at = null;
        $this->save();
    }
}
