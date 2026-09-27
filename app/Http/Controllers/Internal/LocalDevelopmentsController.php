<?php

namespace App\Http\Controllers\Internal;

use App\Http\Controllers\Controller;
use App\Models\Agent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Development applications near a point, scoped to the agent's own cities.
 *
 * The scoping is not cosmetic: without it a Coquitlam tower's page on a Surrey agent's
 * site would list Coquitlam civic applications, which is the cross-agent content problem
 * this platform has had three times already.
 */
class LocalDevelopmentsController extends Controller
{
    /** Statuses worth telling a buyer about. Withdrawn and declined are not news. */
    private const INTERESTING = ['Active Application', 'Approved', 'Conditional Approval', 'Pre-Application'];

    public function nearby(Request $req, string $slug): JsonResponse
    {
        $lat = (float) $req->query('lat', 0);
        $lng = (float) $req->query('lng', 0);
        $km  = min(5.0, max(0.2, (float) $req->query('km', 1.5)));

        if (! $lat || ! $lng) {
            return response()->json(['developments' => []]);
        }

        $agent = Agent::with('territories')->where('slug', $slug)->first();
        if (! $agent) return response()->json(['developments' => []]);

        $cities = $agent->territories->pluck('city')->filter()->unique()->values()->all();
        if (! $cities) return response()->json(['developments' => []]);

        $key = sprintf('devnear_%s_%.4f_%.4f_%.1f', $slug, $lat, $lng, $km);

        $rows = Cache::remember($key, 3600, function () use ($lat, $lng, $km, $cities) {
            // Bounding box first so the index does the work, exact distance after. One
            // degree of latitude is ~111km; longitude shrinks with the cosine of it.
            $dLat = $km / 111.0;
            $dLng = $km / max(1e-6, 111.0 * cos(deg2rad($lat)));

            $candidates = DB::table('local_developments')
                ->whereIn('city', $cities)
                ->whereIn('status', self::INTERESTING)
                ->whereNotNull('latitude')
                ->whereBetween('latitude',  [$lat - $dLat, $lat + $dLat])
                ->whereBetween('longitude', [$lng - $dLng, $lng + $dLng])
                ->limit(200)
                ->get();

            $out = [];
            foreach ($candidates as $r) {
                $d = $this->haversine($lat, $lng, (float) $r->latitude, (float) $r->longitude);
                if ($d > $km) continue;

                $out[] = [
                    'title'        => $r->title,
                    'status'       => $r->status,
                    'address'      => $r->address,
                    'submitted_on' => $r->submitted_on,
                    'distance_km'  => round($d, 2),
                    'source_url'   => $r->source_url,
                ];
            }

            usort($out, fn ($a, $b) => $a['distance_km'] <=> $b['distance_km']);

            return array_slice($out, 0, 6);
        });

        return response()->json(['developments' => $rows]);
    }

    private function haversine(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $r = 6371.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return $r * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }
}
