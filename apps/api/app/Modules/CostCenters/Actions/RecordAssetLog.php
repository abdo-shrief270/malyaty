<?php

namespace App\Modules\CostCenters\Actions;

use App\Modules\Accounts\Support\EntryAccounts;
use App\Modules\Categories\Models\Category;
use App\Modules\Categories\Support\EntryCategories;
use App\Modules\CostCenters\Models\AssetLog;
use App\Modules\CostCenters\Models\CostCenter;
use App\Modules\CostCenters\Support\LogBook;
use App\Modules\CostCenters\Support\Refused;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Transactions\Actions\CreateTransaction;
use App\Modules\Transactions\Actions\UpdateTransaction;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Support\TransactionBook;
use Illuminate\Support\Facades\Gate;

/**
 * Writes down fuel or an odometer reading, and with it the expense: a new one, or one that is recorded already. All of it or
 * nothing. It checks no permission, except that an expense which gets the cost center here has to be one the acting member
 * may change.
 */
final class RecordAssetLog
{
    public function __construct(
        private readonly EntryAccounts $accounts,
        private readonly EntryCategories $categories,
        private readonly CreateTransaction $create,
        private readonly UpdateTransaction $update,
        private readonly TransactionBook $transactions,
        private readonly LogBook $book,
        private readonly WorkspaceContext $context,
        private readonly ActivityLogger $activity,
    ) {}

    /**
     * @param  array{logged_on?: string, odometer?: int|null, fuel_liters?: numeric-string|null, is_full_tank?: bool, note?: string|null, amount?: Money, account_id?: string, category_id?: string, transaction_id?: string}  $data  `amount` and `account_id` together, or `transaction_id`, or none of them
     */
    public function handle(CostCenter $costCenter, array $data): AssetLog
    {
        if ($costCenter->is_archived) {
            // Before the expense says the same about one of its lines.
            throw Refused::conflict('cost_center_is_archived');
        }
        if (isset($data['logged_on'])) {
            $this->book->ensureHasHappened($data['logged_on'], 'logged_on');
        }

        return $this->transactions->together(function () use ($costCenter, $data): AssetLog {
            // First, because the accounts and the transactions come before everything else in the order of the locks.
            $expense = match (true) {
                isset($data['amount'], $data['account_id']) => $this->record($costCenter, $data['amount'], $data['account_id'], $data),
                isset($data['transaction_id']) => $this->choose($costCenter, $data['transaction_id']),
                default => null,
            };

            $this->book->takeTurnForNew($costCenter->id);
            $log = new AssetLog([
                'cost_center_id' => $costCenter->id,
                'logged_on' => $data['logged_on'] ?? $expense->occurred_on ?? $this->book->today(),
                ...array_intersect_key($data, ['odometer' => 1, 'fuel_liters' => 1, 'is_full_tank' => 1, 'note' => 1]),
                'transaction_id' => $expense?->id,
                'created_by' => $this->context->userId(),
            ]);
            $this->book->ensureFits($log);
            $log->save();
            // Who did it would tell everybody who has the private account.
            $this->activity->record('asset_log.created', $log, $log->only(['cost_center_id', 'logged_on', 'odometer', 'fuel_liters', 'is_full_tank']), withoutActor: $expense?->isPrivate() ?? false);

            return $log;
        });
    }

    /**
     * @param  array{logged_on?: string, fuel_liters?: numeric-string|null, category_id?: string, ...}  $data
     */
    private function record(CostCenter $costCenter, Money $amount, string $accountId, array $data): Transaction
    {
        // Before the category: accounts are locked first.
        $this->accounts->one($accountId);

        return $this->create->handle([
            'type' => Transaction::EXPENSE,
            'account_id' => $accountId,
            'amount' => $amount,
            'occurred_on' => $data['logged_on'] ?? $this->book->today(),
            'description' => $costCenter->name,
            'lines' => [[
                'category_id' => isset($data['category_id']) ? $this->categories->one($data['category_id'], Category::EXPENSE)->id : $this->usualCategory(isFuel: isset($data['fuel_liters'])),
                'cost_center_id' => $costCenter->id,
            ]],
        ]);
    }

    /** The one for fuel that every workspace starts with, if it is still there. */
    private function usualCategory(bool $isFuel): ?string
    {
        return ! $isFuel ? null : Category::query()->where('default_key', 'fuel')->where('kind', Category::EXPENSE)->where('is_archived', false)
            ->orderBy('id')->lock('for key share')->first()?->id;
    }

    private function choose(CostCenter $costCenter, string $transactionId): Transaction
    {
        // `for update`: two logs that want the same expense take turns.
        $transaction = $this->transactions->lock([$transactionId])[$transactionId] ?? throw Refused::field('transaction_id', 'transaction_unknown');
        if ($transaction->type !== Transaction::EXPENSE || ! in_array($transaction->status, [Transaction::PENDING, Transaction::POSTED], true)) {
            throw Refused::field('transaction_id', 'transaction_is_no_expense');
        }
        if (AssetLog::query()->where('transaction_id', $transaction->id)->exists()) {
            throw Refused::conflict('transaction_has_log');
        }
        if ($transaction->lines->contains('cost_center_id', $costCenter->id)) {
            return $transaction;
        }
        $line = $transaction->lines->count() === 1 ? $transaction->lines->first() : null;
        if ($line === null || $line->cost_center_id !== null || Gate::denies('update', $transaction)) {
            throw Refused::field('transaction_id', 'transaction_of_other_cost_center');
        }

        return $this->update->handle($transaction, ['lines' => [['id' => $line->id, 'cost_center_id' => $costCenter->id]]]);
    }
}
