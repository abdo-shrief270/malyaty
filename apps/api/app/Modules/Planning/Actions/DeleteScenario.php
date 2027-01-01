<?php

namespace App\Modules\Planning\Actions;

use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Planning\Models\Scenario;
use Illuminate\Support\Facades\DB;

final class DeleteScenario
{
    public function __construct(private readonly WorkspaceContext $context, private readonly ActivityLogger $activity) {}

    public function handle(Scenario $scenario): void
    {
        DB::transaction(function () use ($scenario): void {
            $scenario = Scenario::query()->visibleTo((string) $this->context->userId())->lockForUpdate()->findOrFail($scenario->id);
            $this->activity->record('forecast_scenario.deleted', $scenario, ['name' => $scenario->name]);
            $scenario->delete();
        });
    }
}
