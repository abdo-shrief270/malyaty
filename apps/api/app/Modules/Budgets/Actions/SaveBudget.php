<?php

namespace App\Modules\Budgets\Actions;

use App\Modules\Budgets\Models\Budget;
use App\Modules\Budgets\Models\BudgetAmount;
use App\Modules\Budgets\Support\BudgetBook;
use App\Modules\Budgets\Support\HeldMode;
use App\Modules\Budgets\Support\Month;
use App\Modules\Budgets\Support\Refused;
use App\Modules\Categories\Models\Category;
use App\Modules\Categories\Support\EntryCategories;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Transactions\Support\Dimensions;
use Illuminate\Support\Facades\DB;

/** Sets a budget for a category, a project or a cost center, or changes one. */
final class SaveBudget
{
    public function __construct(
        private readonly BudgetBook $book,
        private readonly EntryCategories $categories,
        private readonly Dimensions $dimensions,
        private readonly WorkspaceContext $context,
        private readonly ActivityLogger $activity,
    ) {}

    /**
     * @param  Budget|null  $budget  null for a new one, which needs `scope_type`, `scope_id` and `amount`
     * @param  array{scope_type?: string, scope_id?: string, period?: string, amount?: Money, rollover?: bool, alert_thresholds?: list<int>, starts_on?: string, ends_on?: string}  $data  only what changes
     */
    public function handle(?Budget $budget, array $data): Budget
    {
        return DB::transaction(function () use ($budget, $data): Budget {
            $this->book->takeTurn();
            $month = $this->book->month();
            $budget = $budget === null
                ? new Budget(['scope_type' => $data['scope_type'] ?? '', 'scope_id' => $data['scope_id'] ?? '', 'period' => $data['period'] ?? Budget::MONTHLY,
                    'currency' => $this->book->currency(), 'starts_on' => Month::first($month), 'created_by' => $this->context->userId()])
                : Budget::query()->ofScopes()->notOverBefore($month)->with('amounts')->findOrFail($budget->id);
            if ($budget->isOfCategory()) {
                $this->book->require(HeldMode::LIMITS);
            }
            if (! $budget->exists) {
                $this->hold($budget);
            }

            return $this->write($budget, $data, $month);
        });
    }

    /**
     * Writes a budget whose scope is held and whose mode is right, with the turn taken.
     *
     * @param  array{amount?: Money, rollover?: bool, alert_thresholds?: list<int>, starts_on?: string, ends_on?: string, ...}  $data
     */
    public function write(Budget $budget, array $data, string $month): Budget
    {
        if (isset($data['amount'])) {
            $this->book->ensureBase($data['amount'], 'amount');
        }
        if ($budget->isTotal()) {
            if ($data['rollover'] ?? false) {
                throw Refused::field('rollover', 'total_has_no_rollover');
            }
        } elseif (isset($data['starts_on']) || isset($data['ends_on'])) {
            throw Refused::field(isset($data['starts_on']) ? 'starts_on' : 'ends_on', 'monthly_has_no_days');
        }
        if (isset($data['alert_thresholds'])) {
            sort($data['alert_thresholds']);
        }
        $budget->fill(array_intersect_key($data, ['rollover' => 1, 'alert_thresholds' => 1, 'starts_on' => 1, 'ends_on' => 1]));
        if ($budget->ends_on !== null && $budget->ends_on < $budget->starts_on) {
            throw Refused::field('ends_on', 'ends_before_start');
        }
        if ($budget->isDirty(['starts_on', 'ends_on'])) {
            $this->ensureAlone($budget);
        }

        $isNew = ! $budget->exists;
        $changes = ActivityLogger::changes($budget);
        // A new amount is for this month and the ones after it, or for all of a budget that is still to come.
        $from = max($month, $budget->firstMonth());
        $old = $isNew ? null : $budget->amountIn($from)->amount;
        $new = isset($data['amount']) ? $data['amount']->amount : $old;
        if ($new !== $old) {
            $changes['amount'] = ['old' => $old, 'new' => $new];
        } elseif ($changes === []) {
            return $budget;
        }
        $budget->save();
        if ($new !== $old) {
            // A total that begins earlier now has the amount of its old first day still to come.
            BudgetAmount::query()->where('budget_id', $budget->id)->where('starts_on', '>', Month::first($from))->delete();
            BudgetAmount::query()->updateOrCreate(['budget_id' => $budget->id, 'starts_on' => Month::first($from)], ['amount' => $new]);
        }
        $this->activity->record($isNew ? 'budget.created' : 'budget.updated', $budget, $isNew
            ? [...$budget->only(['scope_type', 'scope_id', 'period', 'currency', 'rollover', 'alert_thresholds', 'starts_on', 'ends_on']), 'amount' => $new]
            : $changes);

        return $budget->load(Budget::SHOWN);
    }

    private function hold(Budget $budget): void
    {
        $id = (string) $budget->scope_id;
        if ($budget->isOfCategory()) {
            $this->categories->one($id, Category::EXPENSE, 'scope_id', countedOnly: true);

            return;
        }
        // The module of the project or the cost center says whether it is there. Without one nothing is.
        $this->dimensions->hold(Budget::DIMENSIONS[$budget->scope_type], ['scope_id' => $id], []);
        $running = Budget::query()->ofScopes()->where('scope_type', '<>', Budget::CATEGORY)->notOverBefore($this->book->month())->count();
        if ($running >= Budget::MAX_RUNNING) {
            throw Refused::conflict('budget_limit_reached', ['limit' => Budget::MAX_RUNNING]);
        }
    }

    /**
     * No two budgets for one scope on the same day. Everybody has the turn, so none is being added meanwhile. One that is over is no
     * longer in the way: a total that was taken away ended with last month, and its days can be planned again.
     */
    private function ensureAlone(Budget $budget): void
    {
        $others = Budget::query()->notOverBefore($this->book->month())->where('scope_type', $budget->scope_type)->where('scope_id', $budget->scope_id)
            ->when($budget->exists, fn ($query) => $query->whereKeyNot($budget->id))
            ->when($budget->ends_on !== null, fn ($query) => $query->where('starts_on', '<=', $budget->ends_on))
            ->where(fn ($any) => $any->whereNull('ends_on')->orWhere('ends_on', '>=', $budget->starts_on));
        if ($others->exists()) {
            throw Refused::conflict('budget_exists');
        }
    }
}
