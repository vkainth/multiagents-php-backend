<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Listing photo URLs for the agent-site API (config/listing_sources.php).
 *
 * Photos come from boards.listing_images (CloudFront originals, keyed by MLS number, ordered
 * by position) through the signed img.pixilink.com resizer. The old media.pixilinkserver.com
 * URLs in listings.mainpicurl / boards.photos are used only while IMAGE_SERVER_ENABLED=true.
 *
 * List endpoints call prime() on the rows they are about to format, so card() costs one
 * batched query per page instead of one per listing. Ported from bccondosandhomes.com. [2026-12-16]
 */
class ListingPhotoUrl
{
    /** [listingid => original url|null], filled by prime() and card(). */
    private static array $first = [];

    public static function imageServerEnabled(): bool
    {
        return (bool) config('listing_sources.image_server', false);
    }

    /**
     * WHERE clause (on boards.listings) for "this listing has a photo to show". The old
     * mainpicurl/thumbnailurl columns come from the legacy feed, which lags on new listings
     * and points at the old image server, so once that is off the test is listing_images.
     */
    public static function hasPhotoSql(): string
    {
        if (self::imageServerEnabled()) {
            return "(mainpicurl <> '' OR thumbnailurl <> '')";
        }
        return 'EXISTS (SELECT 1 FROM listing_images li WHERE li.listingid = listings.listingid)';
    }

    /** Batch-load the first photo of every row (anything with ->listingid). Returns the rows. */
    public static function prime($rows)
    {
        $ids = [];
        foreach ($rows as $r) {
            $id = trim((string) ($r->listingid ?? ''));
            if ($id !== '' && !array_key_exists($id, self::$first)) {
                $ids[$id] = true;
            }
        }
        foreach (array_chunk(array_keys($ids), 500) as $chunk) {
            $found = DB::connection('mysql_boards')->table('listing_images')
                ->whereIn('listingid', $chunk)->where('position', 1)
                ->pluck('url', 'listingid')->all();
            foreach ($chunk as $id) {
                self::$first[$id] = $found[$id] ?? null;
            }
        }
        return $rows;
    }

    /**
     * Card photo for one listing row: its first listing_images photo, else (only while the old
     * image server is on) mainpicurl / thumbnailurl as before. null = no photo.
     */
    public static function card($row, string $preset = 'md'): ?string
    {
        $id = trim((string) ($row->listingid ?? ''));
        if ($id !== '' && !array_key_exists($id, self::$first)) {
            self::prime([$row]);
        }
        if ($id !== '' && !empty(self::$first[$id])) {
            return self::bridge(self::$first[$id], $preset);
        }
        if (!self::imageServerEnabled()) {
            return null;
        }
        $legacy = $row->mainpicurl ?? null;
        if (!$legacy) {
            $legacy = $row->thumbnailurl ?? null;
        }
        return str_replace('http://', 'https://', (string) $legacy) ?: null;
    }

    /** First photo by MLS number alone (rows without a listing object). */
    public static function forMls(?string $mls, string $preset = 'md'): ?string
    {
        return self::card((object) ['listingid' => $mls], $preset);
    }

    /** Full gallery for one listing: listing_images, else boards.photos while the old server is on. */
    public static function gallery($listing, int $limit = 60): array
    {
        $id = trim((string) ($listing->listingid ?? ''));
        $urls = [];
        if ($id !== '') {
            $urls = DB::connection('mysql_boards')->table('listing_images')
                ->where('listingid', $id)->orderBy('position')->limit($limit)
                ->pluck('url')
                ->map(fn ($u) => self::bridge($u, 'lg'))
                ->filter()->values()->all();
        }
        if (!$urls && self::imageServerEnabled()) {
            $urls = $listing->photos()->orderBy('id')->limit($limit)->get()
                ->map(fn ($p) => config('listing_sources.images.legacy_base')
                    . ltrim(str_replace('images', '', $p->directory . $p->name), '/'))
                ->filter()->values()->all();
            if (!$urls && !empty($listing->mainpicurl)) {
                $urls = [$listing->mainpicurl];
            }
        }
        return $urls;
    }

    /** Signed resizer URL for an original (CloudFront) URL, or the original if no secret is set. */
    public static function bridge(?string $src, string $preset = 'md'): ?string
    {
        if (!$src) {
            return null;
        }
        $secret = config('listing_sources.images.resizer_secret');
        if (!$secret) {
            return $src;
        }
        $sig = hash_hmac('sha256', "$preset:$src", $secret);
        $b64 = rtrim(strtr(base64_encode($src), '+/', '-_'), '=');
        return rtrim(config('listing_sources.images.resizer_url'), '/') . "/$preset/$sig/$b64";
    }
}
