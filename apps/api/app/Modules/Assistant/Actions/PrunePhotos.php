<?php

namespace App\Modules\Assistant\Actions;

use App\Modules\Assistant\Models\Photo;

/** Deletes the photos of the bound workspace whose time is up. The messages stay. */
final class PrunePhotos
{
    /** @return int how many there were */
    public function handle(): int
    {
        return Photo::query()->where('created_at', '<=', now()->subDays(Photo::KEPT_DAYS))->toBase()->delete();
    }
}
