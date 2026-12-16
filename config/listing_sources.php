<?php

/*
 * Photo sources for the agent-site API (App\Services\ListingPhotoUrl, BuildingPhotoUrl).
 * Same scheme as bccondosandhomes.com and fisherly.com. [2026-12-16]
 */
return [

    // false = the old image server (media.pixilinkserver.com) is gone: its URLs are never
    // emitted and boards.photos / condo_images are not read. Listings and buildings that only
    // have photos there show none. Off by default: the owner is cutting it.
    'image_server' => filter_var(env('IMAGE_SERVER_ENABLED', false), FILTER_VALIDATE_BOOLEAN),

    // Listing photos: boards.listing_images (CloudFront originals) via the img.pixilink.com
    // resizer when the secret is set, else the raw CloudFront url. Presets are width-only.
    'images' => [
        'legacy_base'    => 'https://media.pixilinkserver.com/',
        'resizer_url'    => env('BRIDGE_IMG_RESIZER_URL', 'https://img.pixilink.com'),
        'resizer_secret' => env('BRIDGE_IMG_RESIZER_SECRET'),
        'presets'        => ['sm' => 400, 'md' => 800, 'lg' => 1600],
        'default_preset' => 'md',
    ],

    // Building photos: boards.building_photos on the R2 bucket (photos.pixilinkmedia.com).
    // mls_fallback: a building with no photos shows the first photo of the newest MLS
    // listing in its strata instead of none.
    'building_photos' => [
        'mls_fallback' => filter_var(env('BUILDING_PHOTOS_MLS_FALLBACK', false), FILTER_VALIDATE_BOOLEAN),
        'legacy_base'  => 'https://media.pixilinkserver.com/upload/house/images/',
    ],
];
