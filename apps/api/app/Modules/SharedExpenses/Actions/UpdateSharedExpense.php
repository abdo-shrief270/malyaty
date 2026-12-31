<?php

namespace App\Modules\SharedExpenses\Actions;

use App\Modules\Categories\Actions\EnsureSystemCategory;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\SharedExpenses\Models\Share;
use App\Modules\SharedExpenses\Models\SharedExpense;
use App\Modules\SharedExpenses\Support\Division;
use App\Modules\SharedExpenses\Support\ExpenseLines;
use App\Modules\SharedExpenses\Support\Named;
use App\Modules\SharedExpenses\Support\ShareBook;
use App\Modules\Transactions\Actions\UpdateTransaction;
use App\Modules\Transactions\Support\TransactionBook;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * Changes a split: its words, its day, the category of the own part, and who pays what. The lines of the expense and the dues
 * follow. It checks no permission.
 *
 * @phpstan-import-type ShareInput from Division
 */
final class UpdateSharedExpense
{
    public function __construct(
        private readonly Named $named,
        private readonly EnsureSystemCategory $systemCategory,
        private readonly UpdateTransaction $updateTransaction,
        private readonly TransactionBook $book,
        private readonly ShareBook $shares,
        private readonly ActivityLogger $activity,
    ) {}

    /**
     * @param  array{title?: string, group_label?: string|null, due_on?: string|null, category_id?: string|null, split_method?: string, shares?: non-empty-list<ShareInput>}  $data  only what changes; the last two together
     */
    public function handle(SharedExpense $split, array $data): SharedExpense
    {
        $othersId = $this->systemCategory->handle(SharedExpense::PAID_FOR_OTHERS)->id;

        return DB::transaction(function () use ($split, $data, $othersId): SharedExpense {
            [$split, $plan, $changes] = $this->book->together(function () use ($split, $data, $othersId): array {
                $transaction = $this->book->lock([$split->transaction_id])[$split->transaction_id] ?? throw (new ModelNotFoundException)->setModel(SharedExpense::class, [$split->id]);
                // As the last one left it, now that nobody else can change it.
                $split = SharedExpense::query()->with('shares.due')->findOrFail($split->id)->setRelation('transaction', $transaction);

                $plan = isset($data['shares'], $data['split_method']) ? Division::plan($transaction->amount, $data['split_method'], $data['shares']) : null;
                $split->fill([...Arr::only($data, ['title', 'group_label', 'due_on', 'category_id', 'split_method']), ...($plan === null ? [] : ['own_amount' => Division::ownOf($plan)])]);
                if ($plan !== null) {
                    $this->named->holdContacts($plan, array_values(array_filter($split->shares->pluck('contact_id')->all())));
                }
                if ($split->isDirty(['category_id', 'own_amount'])) {
                    // One that is archived may stay on a line, and goes to no new one.
                    $this->named->holdCategory($split->category_id, $split->getRawOriginal('own_amount') > 0 ? $split->getRawOriginal('category_id') : null);
                }
                $changes = ActivityLogger::changes($split);
                // First what the split says, then the lines: KeepExpenseSplit compares them.
                $split->save();
                if (Arr::hasAny($changes, ['category_id', 'own_amount'])) {
                    $transaction = $this->updateTransaction->handle($transaction, ['lines' => ExpenseLines::split($transaction, $transaction->amount, $split->own_amount, $split->category_id, $othersId)], by: 'shared_expenses');
                    $split->setRelation('transaction', $transaction);
                }

                return [$split, $plan, $changes];
            });

            $before = $split->shares->map(fn (Share $share): array => $share->only(['contact_id', 'amount', 'percent']))->all();
            $this->shares->write($split, $plan);
            if ($plan !== null && $plan !== $before) {
                $changes['shares'] = ['old' => $before, 'new' => $plan];
            }
            if ($changes !== []) {
                $this->activity->record('shared_expense.updated', $split, $changes);
            }

            return $split;
        });
    }
}
