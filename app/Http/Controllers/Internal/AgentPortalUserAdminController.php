<?php

namespace App\Http\Controllers\Internal;

use App\Http\Controllers\Controller;
use App\Models\Agent;
use App\Models\AgentPortalUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Team access for one agent's portal, managed from the admin.
 *
 * Everything here is scoped to a single agent_id. There is deliberately no endpoint that
 * lists or edits portal users across agents: the admin UI works agent by agent, and an
 * "all users" view would be one forgotten WHERE clause away from showing one brokerage
 * another's staff.
 */
class AgentPortalUserAdminController extends Controller
{
    public function index(int $agentId): JsonResponse
    {
        $agent = Agent::find($agentId);
        if (! $agent) return response()->json(['error' => 'Agent not found'], 404);

        $users = AgentPortalUser::where('agent_id', $agentId)
            ->orderBy('name')
            ->get()
            ->map(fn (AgentPortalUser $u) => $this->shape($u));

        return response()->json([
            'agent' => ['id' => $agent->id, 'name' => $agent->name, 'slug' => $agent->slug],
            'users' => $users,
        ]);
    }

    public function store(Request $req, int $agentId): JsonResponse
    {
        $agent = Agent::with('settings')->find($agentId);
        if (! $agent) return response()->json(['error' => 'Agent not found'], 404);

        $data = $req->validate([
            'name'  => 'required|string|max:120',
            'email' => 'required|email|max:160',
        ]);

        $email = strtolower(trim($data['email']));

        // Checked against BOTH tables. An address that is already an agent's own login
        // would otherwise create a second account that the auth path never reaches - the
        // agent lookup wins - leaving someone with an invite that silently cannot work.
        if (AgentPortalUser::where('email', $email)->exists()) {
            return response()->json(['error' => 'That email already has portal access'], 422);
        }
        if (Agent::where('email', $email)->exists()) {
            return response()->json(['error' => 'That email is already an agent login'], 422);
        }

        $user = AgentPortalUser::create([
            'agent_id'   => $agent->id,
            'name'       => trim($data['name']),
            'email'      => $email,
            'status'     => 'invited',
            'created_by' => $req->header('X-Admin-Email') ?: 'admin',
        ]);

        $sent = $this->sendInvite($user, $agent);

        return response()->json([
            'user' => $this->shape($user->refresh()),
            'invite_sent' => $sent,
        ], 201);
    }

    /** Re-issue an invite. The previous link stops working the moment this is called. */
    public function invite(Request $req, int $userId): JsonResponse
    {
        $user = AgentPortalUser::find($userId);
        if (! $user) return response()->json(['error' => 'Not found'], 404);

        $agent = Agent::with('settings')->find($user->agent_id);
        if (! $agent) return response()->json(['error' => 'Agent not found'], 404);

        $sent = $this->sendInvite($user, $agent);

        return response()->json(['user' => $this->shape($user->refresh()), 'invite_sent' => $sent]);
    }

    public function update(Request $req, int $userId): JsonResponse
    {
        $user = AgentPortalUser::find($userId);
        if (! $user) return response()->json(['error' => 'Not found'], 404);

        $status = (string) $req->input('status');
        if (! in_array($status, ['active', 'disabled'], true)) {
            return response()->json(['error' => 'status must be active or disabled'], 422);
        }

        // Re-enabling someone who never set a password would leave an 'active' row with
        // no way in; they go back to 'invited' and need a fresh invite.
        if ($status === 'active' && ! $user->password) {
            $user->status = 'invited';
        } else {
            $user->status = $status;
        }

        $user->save();

        return response()->json(['user' => $this->shape($user)]);
    }

    public function destroy(int $userId): JsonResponse
    {
        $user = AgentPortalUser::find($userId);
        if (! $user) return response()->json(['error' => 'Not found'], 404);

        $user->delete();

        return response()->json(['ok' => true]);
    }

    private function shape(AgentPortalUser $u): array
    {
        return [
            'id'            => $u->id,
            'agent_id'      => $u->agent_id,
            'name'          => $u->name,
            'email'         => $u->email,
            'status'        => $u->status,
            'has_password'  => (bool) $u->password,
            'invited_at'    => $u->invited_at?->toDateTimeString(),
            'invite_expires_at' => $u->invite_expires_at?->toDateTimeString(),
            'accepted_at'   => $u->accepted_at?->toDateTimeString(),
            'last_login_at' => $u->last_login_at?->toDateTimeString(),
            'created_by'    => $u->created_by,
        ];
    }

    /**
     * The invite carries a link, never a password.
     *
     * A password in an inbox outlives the account: it survives forwarding, backups and
     * the recipient's next employer. This link expires in seven days, works once, and
     * lets them choose something we never see.
     */
    private function sendInvite(AgentPortalUser $user, Agent $agent): bool
    {
        $raw = $user->issueInvite(7);

        // Built from the agent's OWN domain, because that is where the portal lives.
        $url = $agent->publicUrl('/agent-portal/accept-invite?token=' . $raw);

        $body = "Hi {$user->name},\n\n"
            . "You have been given access to the {$agent->name} website portal, where you can\n"
            . "see enquiries from the site, showing requests, listings and account details.\n\n"
            . "Set your password here:\n\n{$url}\n\n"
            . "The link is valid for 7 days. You will be asked for a one-time code by email\n"
            . "each time you sign in from a new device.\n\n"
            . config('invoicing.company_name', 'Pixilink Solutions') . "\n";

        try {
            Mail::raw($body, function ($m) use ($user, $agent) {
                $m->to($user->email, $user->name)
                  ->from(config('mail.lead_from.address'), $agent->name)
                  ->subject('Your login for the ' . $agent->name . ' portal');
            });
            return true;
        } catch (\Throwable $e) {
            Log::warning('Portal invite email failed for ' . $user->email . ': ' . $e->getMessage());
            return false;
        }
    }
}
