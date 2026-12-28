<?php

namespace App\Modules\AccountData\Actions;

use App\Modules\AccountData\Models\DataExport;
use App\Modules\AccountData\Support\StoredFiles;

/** Deletes the copies whose time is up. */
final class PruneDataExports
{
    /** @return int how many there were */
    public function handle(): int
    {
        $deleted = 0;
        foreach (DataExport::query()->where('expires_at', '<=', now())->lazyById(100) as $export) {
            if ($export->disk !== null && $export->path !== null) {
                StoredFiles::delete($export->disk, $export->path);
            }
            $export->delete();
            $deleted++;
        }

        return $deleted;
    }
}
