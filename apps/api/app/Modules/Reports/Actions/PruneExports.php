<?php

namespace App\Modules\Reports\Actions;

use App\Modules\Reports\Models\ReportExport;
use Illuminate\Database\Eloquent\Builder;
use RuntimeException;

/** Deletes the files of the bound workspace whose day is over, and the requests nothing came of. */
final class PruneExports
{
    /** @return int how many there were */
    public function handle(): int
    {
        $deleted = 0;
        $old = ReportExport::query()->where(fn (Builder $exports) => $exports->where('expires_at', '<=', now())
            ->orWhere(fn (Builder $none) => $none->whereNull('expires_at')->where('created_at', '<=', now()->subHours((int) config('reports.exports.hours')))));
        foreach ($old->lazyById(100) as $export) {
            if (! $export->deleteFile()) {
                // The row stays and is tried again the next night.
                report(new RuntimeException("The disk [{$export->disk}] did not delete a report."));

                continue;
            }
            $export->delete();
            $deleted++;
        }

        return $deleted;
    }
}
