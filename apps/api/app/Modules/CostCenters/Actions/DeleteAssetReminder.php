<?php

namespace App\Modules\CostCenters\Actions;

use App\Modules\CostCenters\Models\AssetReminder;
use App\Modules\Kernel\Activity\ActivityLogger;
use Illuminate\Support\Facades\DB;

final class DeleteAssetReminder
{
    public function __construct(private readonly ActivityLogger $activity) {}

    public function handle(AssetReminder $reminder): void
    {
        DB::transaction(function () use ($reminder): void {
            $reminder = AssetReminder::query()->lockForUpdate()->findOrFail($reminder->id);
            $this->activity->record('asset_reminder.deleted', $reminder, $reminder->only(['cost_center_id', 'title', 'due_on', 'due_odometer']));
            $reminder->delete();
        });
    }
}
