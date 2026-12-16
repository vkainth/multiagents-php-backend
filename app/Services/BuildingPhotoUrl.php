<?php

namespace App\Services;

use App\Models\BuildingPhoto;
use Illuminate\Support\Facades\DB;

/**
 * Building photo URLs for the agent-site API (config/listing_sources.php 'building_photos').
 *
 * Photos come from boards.building_photos on the R2 bucket, looked up by strata_no; optionally
 * the newest MLS listing photo of the strata when the building has none (mls_fallback). The old
 * pixilink_360.condo_images files on media.pixilinkserver.com are used only while
 * IMAGE_SERVER_ENABLED=true and R2 has nothing. Ported from bccondosandhomes.com. [2026-12-16]
 */
class BuildingPhotoUrl
{
    /** Gallery URLs for one building, up to $limit. */
    public static function gallery($building, int $limit = 12): array
    {
        $strata = trim((string) ($building->strata_no ?? ''));
        if ($strata === '') {
            return [];
        }
        $urls = BuildingPhoto::gallery($strata)->limit($limit)->pluck('image_url')
            ->filter()->values()->all();
        if (!$urls && config('listing_sources.building_photos.mls_fallback')) {
            $mls = self::mlsUrl($strata);
            $urls = $mls ? [$mls] : [];
        }
        if (!$urls && ListingPhotoUrl::imageServerEnabled()) {
            $urls = $building->photos()->limit($limit)->get()
                ->pluck('image_name')->filter()
                ->map(fn ($name) => config('listing_sources.building_photos.legacy_base') . $name)
                ->values()->all();
        }
        return $urls;
    }

    /** First photo URL of one building, or null. */
    public static function first($building): ?string
    {
        return self::gallery($building, 1)[0] ?? null;
    }

    /** First photo per strata (batched, for building grids): [strata_no => url]. */
    public static function firstUrls(array $strataNos): array
    {
        $strataNos = array_values(array_filter(array_unique(array_map('trim', $strataNos))));
        if (!$strataNos) {
            return [];
        }
        return BuildingPhoto::whereIn('strata_no', $strataNos)->whereNull('deleted_at')
            ->orderBy('strata_no')->orderBy('sort_order')->orderBy('id')
            ->get(['strata_no', 'image_url'])->groupBy('strata_no')
            ->map(fn ($group) => $group->first()->image_url)
            ->filter()->toArray();
    }

    /** First photo of the newest MLS listing in this strata that has photos (indexed lookups only). */
    private static function mlsUrl(string $strata): ?string
    {
        $db = DB::connection('mysql_boards');
        $ids = $db->table('listings')->where('strata_no', $strata)
            ->orderByDesc('id')->limit(20)->pluck('listingid')->filter()->all();
        if (!$ids) {
            return null;
        }
        $imgs = $db->table('listing_images')->whereIn('listingid', $ids)->where('position', 1)
            ->pluck('url', 'listingid');
        foreach ($ids as $id) {
            if (!empty($imgs[$id])) {
                return ListingPhotoUrl::bridge($imgs[$id], 'lg');
            }
        }
        return null;
    }
}
