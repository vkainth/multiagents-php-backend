<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * boards.building_photos - condo building photos managed in the booking app, stored as WebP
 * in the public R2 bucket (photos.pixilinkmedia.com): image_url (up to 1600px) + thumb_url
 * (up to 400px). Replaces pixilink_360.condo_images on media.pixilinkserver.com.
 * Read-only here. Same model as bccondosandhomes.com. [2026-12-16]
 */
class BuildingPhoto extends Model
{
    protected $connection = 'mysql_boards';
    protected $table = 'building_photos';
    public $timestamps = false;

    /** Live gallery rows for one strata plan, in gallery order. */
    public function scopeGallery($query, string $strataNo)
    {
        return $query->where('strata_no', $strataNo)->whereNull('deleted_at')
            ->orderBy('sort_order')->orderBy('id');
    }
}
