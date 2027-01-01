<?php

namespace App\Modules\CostCenters\Actions;

use App\Modules\CostCenters\Models\AssetLog;
use App\Modules\CostCenters\Support\LogBook;
use App\Modules\Kernel\Activity\ActivityLogger;
use Illuminate\Support\Facades\DB;

/** Corrects a log. Its expense is changed where all expenses are. */
final class UpdateAssetLog
{
    public function __construct(private readonly LogBook $book, private readonly ActivityLogger $activity) {}

    /**
     * @param  array{logged_on?: string, odometer?: int|null, fuel_liters?: numeric-string|null, is_full_tank?: bool, note?: string|null}  $data  only what changes
     */
    public function handle(AssetLog $log, array $data): AssetLog
    {
        return DB::transaction(function () use ($log, $data): AssetLog {
            $this->book->takeTurn($log->cost_center_id);
            // Everything that changes a log has the turn, so it is as it is read here.
            $log = AssetLog::query()->findOrFail($log->id);
            if (array_key_exists('fuel_liters', $data) && $data['fuel_liters'] === null) {
                // There is no full tank without fuel.
                $data += ['is_full_tank' => false];
            }
            $log->fill($data);
            if (! $log->isDirty()) {
                return $log;
            }
            $this->book->ensureFits($log);
            $changes = ActivityLogger::changes($log);
            $log->save();
            $this->book->forgetAnnouncements($log->cost_center_id);
            $this->activity->record('asset_log.updated', $log, $changes, withoutActor: $log->hidesItsMaker());

            return $log;
        });
    }
}
