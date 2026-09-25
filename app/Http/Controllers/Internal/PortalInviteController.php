<?php

namespace App\Http\Controllers\Internal;

use App\Http\Controllers\Controller;
use App\Models\Agent;
use App\Models\AgentPortalUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Redeeming a team invite.
 *
 * Reached by someone who is not signed in - that is the whole point - so it sits outside
 * the admin-secret group and is throttled instead. The token is the only credential, and
 * only its hash is stored, so guessing is the only attack and 48 random characters make
 * that pointless.
 */
class PortalInviteController extends Controller
{
    /** What the set-password page shows before anything is submitted. */
    public function check(Request $req): JsonResponse
    {
        $user = AgentPortalUser::findByInvite((string) $req->query('token', ''));

        if (! $user || $user->status === 'disabled') {
            return response()->json(['valid' => false], 404);
        }

        $agent = Agent::find($user->agent_id);

        return response()->json([
            'valid'      => true,
            'name'       => $user->name,
            'email'      => $user->email,
            'agent_name' => $agent?->name,
        ]);
    }

    public function accept(Request $req): JsonResponse
    {
        $data = $req->validate([
            'token'    => 'required|string|max:120',
            'password' => 'required|string|min:10|max:200',
        ]);

        $user = AgentPortalUser::findByInvite($data['token']);

        if (! $user || $user->status === 'disabled') {
            return response()->json(['error' => 'This invite has expired or already been used'], 404);
        }

        $user->acceptInvite($data['password']);

        return response()->json(['ok' => true, 'email' => $user->email]);
    }
}
