<?php

namespace App\Http\Controllers\Internal;

use App\Http\Controllers\Controller;
use App\Models\Agent;
use App\Models\Buildings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * An agent's own notes on the buildings they work.
 *
 * This is the one thing a national portal cannot copy: REW has the same MLS feed, the
 * same photos and the same price history, but nobody at REW knows that the 07 stack gets
 * afternoon sun. The notes are short, written by the agent, and rendered as their words.
 *
 * Everything is scoped to the agent in the path. A note belongs to one agent and appears
 * only on that agent's site.
 */
class AgentLocalNotesController extends Controller
{
    /** The three fields worth asking for. The table holds more; nobody fills in eight. */
    private const FIELDS = [
        'desirability'    => 'What stands out about it',
        'buyer_profile'   => 'Who it suits',
        'common_problems' => 'What to watch for',
    ];

    public function index(Request $req, int $agentId): JsonResponse
    {
        $agent = Agent::with('territories')->find($agentId);
        if (! $agent) return response()->json(['error' => 'Agent not found'], 404);

        $cities = $agent->territories->pluck('city')->filter()->unique()->values()->all();
        if (! $cities) return response()->json(['fields' => self::FIELDS, 'buildings' => []]);

        $q = trim((string) $req->query('q', ''));

        // Buildings this agent already wrote about come first and are always included,
        // so a note can be found again without remembering the building's name.
        $annotated = DB::table('building_agent_takes')->where('agent_id', $agentId)->pluck('building_id')->all();

        $query = Buildings::whereIn('city', $cities);

        if ($q !== '') {
            $query->where(function ($sub) use ($q) {
                $sub->where('name', 'like', '%' . $q . '%')
                    ->orWhere('geo_address', 'like', '%' . $q . '%');
            });
        } elseif ($annotated) {
            $query->whereIn('id', $annotated);
        } else {
            // No search and nothing written yet: show the biggest buildings in the
            // territory, which is where an agent's knowledge is densest.
            $query->orderByDesc('units_in_strata');
        }

        $buildings = $query->limit(30)->get(['id', 'name', 'geo_address', 'city', 'subarea', 'slug', 'units_in_strata']);

        $takes = DB::table('building_agent_takes')
            ->where('agent_id', $agentId)
            ->whereIn('building_id', $buildings->pluck('id')->all())
            ->get()
            ->keyBy('building_id');

        return response()->json([
            'fields'    => self::FIELDS,
            'buildings' => $buildings->map(function ($b) use ($takes) {
                $t = $takes->get($b->id);
                return [
                    'id'       => $b->id,
                    'name'     => $b->name,
                    'address'  => $b->geo_address,
                    'city'     => $b->city,
                    'subarea'  => $b->subarea,
                    'slug'     => $b->slug,
                    'units'    => $b->units_in_strata,
                    'note'     => $t ? [
                        'desirability'    => $t->desirability,
                        'buyer_profile'   => $t->buyer_profile,
                        'common_problems' => $t->common_problems,
                        'updated_at'      => $t->updated_at,
                    ] : null,
                ];
            })->values(),
        ]);
    }

    public function store(Request $req, int $agentId): JsonResponse
    {
        $agent = Agent::with('territories')->find($agentId);
        if (! $agent) return response()->json(['error' => 'Agent not found'], 404);

        $data = $req->validate([
            'building_id'     => 'required|string|max:255',
            'desirability'    => 'nullable|string|max:1200',
            'buyer_profile'   => 'nullable|string|max:1200',
            'common_problems' => 'nullable|string|max:1200',
        ]);

        // The building must be in this agent's own territory. Without this an agent
        // could write a note onto any building on the platform by posting its id.
        $cities = $agent->territories->pluck('city')->filter()->unique()->all();
        $building = Buildings::where('id', $data['building_id'])->whereIn('city', $cities)->first();
        if (! $building) {
            return response()->json(['error' => 'That building is not in your area'], 403);
        }

        $row = [
            'building_id' => $data['building_id'],
            'agent_id'    => $agentId,
            'updated_at'  => now(),
        ];
        foreach (array_keys(self::FIELDS) as $f) {
            $v = trim((string) ($data[$f] ?? ''));
            $row[$f] = $v === '' ? null : $v;
        }

        $exists = DB::table('building_agent_takes')
            ->where('building_id', $data['building_id'])->where('agent_id', $agentId)->exists();

        if ($exists) {
            DB::table('building_agent_takes')
                ->where('building_id', $data['building_id'])->where('agent_id', $agentId)
                ->update($row);
        } else {
            $row['created_at'] = now();
            DB::table('building_agent_takes')->insert($row);
        }

        return response()->json(['ok' => true]);
    }
}
