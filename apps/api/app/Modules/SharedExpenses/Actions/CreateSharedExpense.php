<?php

namespace App\Modules\SharedExpenses\Actions;

use App\Modules\Accounts\Support\EntryAccounts;
use App\Modules\Categories\Actions\EnsureSystemCategory;
use App\Modules\Contacts\Models\DuePayment;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\PeopleLedger\Support\Loans;
use App\Modules\SharedExpenses\Models\SharedExpense;
use App\Modules\SharedExpenses\Support\Division;
use App\Modules\SharedExpenses\Support\ExpenseLines;
use App\Modules\SharedExpenses\Support\Named;
use App\Modules\SharedExpenses\Support\Refused;
use App\Modules\SharedExpenses\Support\ShareBook;
use App\Modules\Transactions\Actions\CreateTransaction;
use App\Modules\Transactions\Actions\UpdateTransaction;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Support\TransactionBook;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Splits an expense: a new one, or one that is recorded. Everything or nothing.
 *
 * Two who split one expense at once wait for each other at the transaction, and the second finds the first one's split. Who
 * hides its account waits too, or is seen: then the expense is not there for others.
 *
 * It checks no permission. The acting member has to see the account or the expense.
 *
 * @phpstan-import-type ShareInput from Division
 * @phpstan-import-type PlannedShare from Division
 *
 * @phpstan-type NewExpense array{account_id: string, amount: Money, occurred_on?: string, description?: string|null, contact_id?: string|null, tag_ids?: list<string>, fx_typed?: array{rate: string, per: string}|null}
 */
final class CreateSharedExpense
{
    public function __construct(
        private readonly EntryAccounts $accounts,
        private readonly Named $named,
        private readonly EnsureSystemCategory $systemCategory,
        private readonly CreateTransaction $createTransaction,
        private readonly UpdateTransaction $updateTransaction,
        private readonly TransactionBook $book,
        private readonly ShareBook $shares,
        private readonly WorkspaceContext $context,
        private readonly ActivityLogger $activity,
    ) {}

    /**
     * @param  array{title: string, split_method: string, shares: non-empty-list<ShareInput>, group_label?: string|null, due_on?: string|null, category_id?: string|null, transaction_id?: string, expense?: NewExpense}  $data  with `transaction_id` or `expense`
     */
    public function handle(array $data): SharedExpense
    {
        // Before any lock, because it may have to be made.
        $othersId = $this->systemCategory->handle(SharedExpense::PAID_FOR_OTHERS)->id;

        return DB::transaction(function () use ($data, $othersId): SharedExpense {
            [$split, $plan] = $this->book->together(fn (): array => match (true) {
                isset($data['transaction_id']) => $this->ofRecorded($data['transaction_id'], $data, $othersId),
                isset($data['expense']) => $this->ofNew($data['expense'], $data, $othersId),
                default => throw new InvalidArgumentException('A split needs an expense.'),
            });
            $this->shares->write($split, $plan);
            $this->activity->record('shared_expense.created', $split, [
                ...$split->only(['transaction_id', 'title', 'group_label', 'split_method', 'category_id', 'own_amount', 'due_on']), 'shares' => $plan,
            ]);

            return $split;
        });
    }

    /**
     * @param  NewExpense  $expense
     * @param  array<string, mixed>  $data
     * @return array{SharedExpense, non-empty-list<PlannedShare>}
     */
    private function ofNew(array $expense, array $data, string $othersId): array
    {
        $total = $expense['amount'];
        $plan = Division::plan($total, $data['split_method'], $data['shares']);
        $this->accounts->one($expense['account_id']);
        $categoryId = $data['category_id'] ?? null;
        $this->named->holdContacts($plan);
        $this->named->holdCategory($categoryId);
        $own = Division::ownOf($plan);
        $transaction = $this->createTransaction->handle([
            'type' => Transaction::EXPENSE,
            ...$expense,
            'description' => $expense['description'] ?? $data['title'],
            'lines' => ExpenseLines::split(null, $total, $own, $categoryId, $othersId),
        ]);
        if (! $transaction->isPosted()) {
            // Nobody owes a part of what is not paid.
            throw Refused::because('split_needs_approval');
        }

        return [$this->store($transaction, $data, $categoryId, $own), $plan];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{SharedExpense, non-empty-list<PlannedShare>}
     */
    private function ofRecorded(string $id, array $data, string $othersId): array
    {
        $transaction = $this->book->lock([$id])[$id] ?? throw Refused::fields(['transaction_id' => 'expense_unknown']);
        if ($transaction->type !== Transaction::EXPENSE || ! $transaction->isPosted()) {
            throw Refused::fields(['transaction_id' => 'expense_not_posted']);
        }
        if (SharedExpense::query()->where('transaction_id', $id)->exists()) {
            throw Refused::because('expense_already_split');
        }
        if (DuePayment::query()->where('transaction_id', $id)->exists()) {
            // The other way round KeepExpenseSplit refuses it: one expense does not count for two debts.
            throw Refused::because('expense_pays_due');
        }
        if ($transaction->lines->count() !== 1) {
            throw Refused::because('expense_has_several_lines');
        }
        $current = $transaction->lines->firstOrFail()->category_id;
        if (Loans::dueIdOf($transaction) !== null || ! $this->named->counts($current)) {
            throw Refused::because('expense_is_not_spending');
        }

        $plan = Division::plan($transaction->amount, $data['split_method'], $data['shares']);
        $categoryId = array_key_exists('category_id', $data) ? $data['category_id'] : $current;
        $this->named->holdContacts($plan);
        $this->named->holdCategory($categoryId, $current);
        $own = Division::ownOf($plan);
        // While there is no split yet that keeps the lines as they are.
        $transaction = $this->updateTransaction->handle($transaction, ['lines' => ExpenseLines::split($transaction, $transaction->amount, $own, $categoryId, $othersId)], by: 'shared_expenses');

        return [$this->store($transaction, $data, $categoryId, $own), $plan];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function store(Transaction $transaction, array $data, ?string $categoryId, int $own): SharedExpense
    {
        $split = SharedExpense::query()->create([
            ...Arr::only($data, ['title', 'group_label', 'split_method', 'due_on']),
            'transaction_id' => $transaction->id, 'category_id' => $categoryId, 'own_amount' => $own, 'created_by' => $this->context->userId(),
        ]);

        return $split->setRelation('transaction', $transaction);
    }
}
