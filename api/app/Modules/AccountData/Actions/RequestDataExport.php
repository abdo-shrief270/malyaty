<?php

namespace App\Modules\AccountData\Actions;

use App\Modules\AccountData\Jobs\BuildDataExportJob;
use App\Modules\AccountData\Models\DataExport;
use App\Modules\AccountData\Support\StoredFiles;
use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Http\Errors\ApiException;
use Illuminate\Support\Facades\DB;

/** Starts a copy of the user's data. It replaces the one they had. */
final class RequestDataExport
{
    /**
     * @throws ApiException `409 export_running`
     */
    public function handle(User $user): DataExport
    {
        return DB::transaction(function () use ($user): DataExport {
            // Two clicks make one copy.
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            $last = DataExport::query()->where('user_id', $user->id)->first();
            if ($last?->state() === DataExport::QUEUED) {
                throw ApiException::conflict('export_running', __('account_data::errors.export_running'));
            }
            $last?->delete();

            $export = DataExport::query()->create(['user_id' => $user->id, 'status' => DataExport::QUEUED]);

            DB::afterCommit(function () use ($last, $export): void {
                if ($last?->disk !== null && $last->path !== null) {
                    rescue(fn () => StoredFiles::delete((string) $last->disk, (string) $last->path));
                }
                BuildDataExportJob::dispatch($export->id);
            });

            return $export;
        });
    }
}
