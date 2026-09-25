<?php

namespace App\Http\Controllers\Internal;

use App\Http\Controllers\Controller;
use App\Models\Agent;
use App\Services\PortalPasswordReset;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Reached by someone who cannot sign in, so it sits outside the admin-secret group.
 */
class PortalPasswordResetController extends Controller
{
    public function __construct(private readonly PortalPasswordReset $resets) {}

    public function request(Request $req): JsonResponse
    {
        $data = $req->validate(['email' => 'required|email|max:160']);

        $this->resets->request($data['email'], $req->header('CF-Connecting-IP') ?: $req->ip());

        // Always the same answer. Telling the caller whether the address exists turns
        // this form into a free membership check for anyone holding a list of emails.
        return response()->json(['ok' => true]);
    }

    public function check(Request $req): JsonResponse
    {
        $row = $this->resets->find((string) $req->query('token', ''));

        if (! $row) {
            return response()->json(['valid' => false], 404);
        }

        $agentId = $row->subject_type === 'agent'
            ? $row->subject_id
            : \App\Models\AgentPortalUser::find($row->subject_id)?->agent_id;

        return response()->json([
            'valid'      => true,
            'email'      => $row->email,
            'agent_name' => Agent::find($agentId)?->name,
        ]);
    }

    public function reset(Request $req): JsonResponse
    {
        $data = $req->validate([
            'token'    => 'required|string|max:120',
            'password' => 'required|string|min:10|max:200',
        ]);

        $row = $this->resets->find($data['token']);

        if (! $row) {
            return response()->json(['error' => 'This link has expired or already been used'], 404);
        }

        if (! $this->resets->apply($row, $data['password'])) {
            return response()->json(['error' => 'That account no longer exists'], 404);
        }

        return response()->json(['ok' => true, 'email' => $row->email]);
    }
}
