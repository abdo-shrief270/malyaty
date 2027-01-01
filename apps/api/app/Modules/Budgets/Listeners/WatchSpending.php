<?php

namespace App\Modules\Budgets\Listeners;

use App\Modules\Budgets\Jobs\CheckBudgets;
use App\Modules\Budgets\Support\HeldMode;
use App\Modules\Budgets\Support\Month;
use App\Modules\Kernel\Entitlements\ModuleGate;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Transactions\Events\TransactionEffectChanged;
use App\Modules\Transactions\Models\Transaction;
use Illuminate\Support\Facades\DB;

/** Something was spent, or a posted expense changed: has the budgets of its lines looked at, once it is committed. */
final class WatchSpending
{
    public function __construct(private readonly WorkspaceContext $context, private readonly ModuleGate $modules) {}

    public function handle(TransactionEffectChanged $event): void
    {
        // What does not count any more gets nothing to a threshold.
        if ($event->after?->type !== Transaction::EXPENSE) {
            return;
        }
        $workspace = $this->context->workspace();
        $hasMode = ! $workspace instanceof Workspace || $workspace->budget_mode !== HeldMode::NONE;
        $month = Month::of($event->after->occurredOn);
        $checks = [];
        foreach ($event->after->lines as $line) {
            $touched = [$hasMode ? $line['category_id'] : null, $line['project_id'], $line['cost_center_id']];
            if (array_filter($touched) !== []) {
                $checks[implode(':', $touched)] = $touched;
            }
        }
        if ($checks === [] || ! $this->modules->enabled('budgets')) {
            return;
        }

        $workspaceId = $this->context->requireId('Checking budgets');
        $ownerId = $event->transaction->isPrivate() ? $event->transaction->owner_user_id : null;
        // Only now, and not with the job's own afterCommit: its turn in the queue is taken when it is dispatched, and a check that runs
        // before this is committed would not see it.
        DB::afterCommit(function () use ($workspaceId, $month, $ownerId, $checks): void {
            foreach ($checks as $touched) {
                CheckBudgets::dispatch($workspaceId, $month, $ownerId, ...$touched);
            }
        });
    }
}
