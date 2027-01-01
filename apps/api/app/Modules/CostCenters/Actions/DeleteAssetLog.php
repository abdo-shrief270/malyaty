<?php

namespace App\Modules\CostCenters\Actions;

use App\Modules\CostCenters\Models\AssetLog;
use App\Modules\CostCenters\Support\LogBook;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Transactions\Actions\VoidTransaction;
use App\Modules\Transactions\Support\TransactionBook;
use Illuminate\Support\Facades\Gate;

/** Deletes a log, and cancels its expense if that is asked for and the acting member may. Otherwise the expense stays recorded. */
final class DeleteAssetLog
{
    public function __construct(
        private readonly TransactionBook $transactions,
        private readonly VoidTransaction $void,
        private readonly LogBook $book,
        private readonly WorkspaceContext $context,
        private readonly ActivityLogger $activity,
    ) {}

    public function handle(AssetLog $log, bool $cancelTransaction): void
    {
        $this->transactions->together(function () use ($log, $cancelTransaction): void {
            if ($cancelTransaction) {
                $this->cancelExpense($log);
            }
            $this->book->takeTurn($log->cost_center_id);
            $log = AssetLog::query()->findOrFail($log->id);
            $this->activity->record('asset_log.deleted', $log, $log->only(['cost_center_id', 'logged_on', 'odometer', 'fuel_liters']), withoutActor: $log->hidesItsMaker());
            $log->delete();
            $this->book->forgetAnnouncements($log->cost_center_id);
        });
    }

    /** Nothing happens when there is none the acting member sees: the answer is the same then, whatever the reason. */
    private function cancelExpense(AssetLog $log): void
    {
        if ($log->transaction_id === null || ! $this->context->can('transactions.view')) {
            return;
        }
        // Locked before the turn, and nobody else changes it from here on.
        $transaction = $this->transactions->lock([$log->transaction_id])[$log->transaction_id] ?? null;
        if ($transaction === null || $log->partOf($transaction) === null) {
            return;
        }
        Gate::authorize('delete', $transaction);
        $this->void->handle($transaction, (string) __('cost_centers::errors.cancelled_with_log'));
    }
}
