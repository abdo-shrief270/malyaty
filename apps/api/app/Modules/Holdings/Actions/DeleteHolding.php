<?php

namespace App\Modules\Holdings\Actions;

use App\Modules\Holdings\Models\Holding;
use App\Modules\Holdings\Support\PayoutPlan;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Support\Facades\DB;

/** Takes a holding out of every day of the net worth, and what it still would have paid out of the plans. It does not come back. */
final class DeleteHolding
{
    public function __construct(private readonly WorkspaceContext $context, private readonly PayoutPlan $payouts, private readonly ActivityLogger $activity) {}

    public function handle(Holding $holding): void
    {
        DB::transaction(function () use ($holding): void {
            $holding = Holding::query()->visibleTo((string) $this->context->userId())->lockForUpdate()->findOrFail($holding->id);
            $this->payouts->follow($holding, false, clone $holding);
            $this->activity->record('holding.deleted', $holding, $holding->only(['type', 'name']));
            $holding->delete();
        });
    }
}
