<?php

namespace App\Modules\Budgets\Actions;

use App\Modules\Budgets\Events\BudgetThresholdReached;
use App\Modules\Budgets\Models\Budget;
use App\Modules\Budgets\Models\BudgetAlert;
use App\Modules\Budgets\Support\BudgetBook;
use App\Modules\Budgets\Support\Envelopes;
use App\Modules\Budgets\Support\EnvelopeStatus;
use App\Modules\Budgets\Support\ExpenseCategories;
use App\Modules\Budgets\Support\GroupStatus;
use App\Modules\Budgets\Support\HeldMode;
use App\Modules\Budgets\Support\LimitStatus;
use App\Modules\Budgets\Support\Month;
use App\Modules\Budgets\Support\MonthlySpending;
use App\Modules\Budgets\Support\Spending;
use App\Modules\Budgets\Support\Usage;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Tenancy\Models\WorkspaceMember;
use App\Modules\Tenancy\Support\PermissionResolver;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Support\NotAMember;
use App\Modules\Transactions\Support\OnBehalfOf;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Raises `budget.threshold` for the budgets that a line in this category, project or cost center counts for, in the month of the line,
 * and in the current one when what is left moves on into it. For a job: nobody may be acting.
 *
 * After shared spending: what that alone reached is for everybody. Then each member who has something private looks at it as they see it,
 * and what only their view reached is for them alone. After private spending only its owner looks, and nobody else learns that there
 * was any. Somebody who may not see budgets is not told.
 *
 * @phpstan-type Reached array{type: string, key: string, month: string|null, usage: Usage}
 */
final class RaiseBudgetAlerts
{
    public function __construct(
        private readonly BudgetBook $book,
        private readonly Spending $spending,
        private readonly LimitStatus $limits,
        private readonly EnvelopeStatus $envelopes,
        private readonly GroupStatus $groups,
        private readonly OnBehalfOf $onBehalfOf,
        private readonly PermissionResolver $permissions,
        private readonly WorkspaceContext $context,
    ) {}

    /**
     * @param  string|null  $ownerId  whose private spending it was, null for a shared one
     */
    public function handle(string $month, ?string $categoryId, ?string $projectId = null, ?string $costCenterId = null, ?string $ownerId = null): void
    {
        $look = fn (): array => $this->look($month, array_filter([Budget::CATEGORY => $categoryId, Budget::PROJECT => $projectId, Budget::COST_CENTER => $costCenterId]));
        if ($ownerId === null) {
            $this->raise($look(), null);
        }

        // Ids only, and only to ask for each of them what they see themselves.
        $userIds = $ownerId !== null ? [$ownerId] : Transaction::query()->posted()->where('type', Transaction::EXPENSE)->where('visibility', Transaction::VISIBILITY_PRIVATE)
            ->where('occurred_on', '<=', Month::last(max($month, $this->book->month())))->distinct()->pluck('owner_user_id')->all();
        foreach (WorkspaceMember::query()->whereIn('user_id', $userIds)->with('role.permissions')->orderBy('id')->get() as $member) {
            if (! in_array('budgets.view', $this->permissions->for($member->role), true)) {
                continue;
            }
            try {
                $this->raise($this->onBehalfOf->run($member->user_id, $look), $member->user_id);
            } catch (NotAMember) {
                // They left. Nobody else learns of it.
            }
        }
    }

    /**
     * What is spent of everything a line in these counts for, as the acting member sees it, or as everybody does when nobody acts.
     *
     * @param  array<string, string>  $scopes  ids by the type of the scope
     * @return list<Reached>
     */
    private function look(string $month, array $scopes): array
    {
        $categories = ExpenseCategories::read();
        $categoryId = $scopes[Budget::CATEGORY] ?? null;
        $parentId = $categoryId === null ? null : $categories->parentOf($categoryId);
        $found = [];
        foreach (array_unique([$month, max($month, $this->book->month())]) as $each) {
            $mode = $this->book->modeIn($each);

            $budgets = $this->budgets($each, $scopes, $parentId)->where('period', Budget::MONTHLY)
                ->when($mode->mode !== HeldMode::LIMITS, fn ($query) => $query->where('scope_type', '<>', Budget::CATEGORY))->get()
                // In a later month only what the line moved on into.
                ->filter(fn (Budget $budget): bool => $each === $month
                    || ($budget->rollover && ($budget->isOfCategory() ? $mode->from($budget->firstMonth()) : $budget->firstMonth()) <= $month))->values();
            if ($budgets->isNotEmpty()) {
                $read = $this->spending->months($this->limits->readFrom($budgets, $each, $mode), $each);
                foreach ($this->limits->in($each, $budgets, $mode, $categories, $read) as $id => $usage) {
                    $found[] = ['type' => BudgetAlert::BUDGET, 'key' => $id, 'month' => $each, 'usage' => $usage];
                }
            }

            if ($categoryId !== null && $mode->mode === HeldMode::ENVELOPES && $mode->from($month) === $month) {
                $envelopes = $this->envelopes->in($each, $mode, $categories);
                $payer = Envelopes::payer($categoryId, $parentId, fn (string $id): bool => isset($envelopes->usages[$id]));
                if ($payer !== null && ($each === $month || $envelopes->rollovers[$payer])) {
                    $found[] = ['type' => BudgetAlert::ENVELOPE, 'key' => $payer, 'month' => $each, 'usage' => $envelopes->usages[$payer]];
                }
            }

            $group = $categoryId === null ? null : $categories->groupOf($categoryId);
            if ($group !== null && $each === $month && $mode->mode === HeldMode::PERCENTAGE) {
                $usage = $this->groups->in($each, $categories, $this->spending->months($each, $each))->usages[$group];
                if ($usage->amount > 0) {
                    $found[] = ['type' => BudgetAlert::GROUP, 'key' => $group, 'month' => $each, 'usage' => $usage];
                }
            }
        }

        // One amount for all its days, so all that is recorded counts, also after the month of the line.
        foreach ($this->budgets($month, $scopes, $parentId)->where('period', Budget::TOTAL)->get() as $budget) {
            $last = Month::of((string) $budget->ends_on);
            $usages = $this->limits->in($last, $budget->newCollection([$budget]), new HeldMode(HeldMode::NONE, null), $categories, new MonthlySpending([], []));
            $found[] = ['type' => BudgetAlert::BUDGET, 'key' => $budget->id, 'month' => null, 'usage' => $usages[$budget->id]];
        }

        return $found;
    }

    /**
     * That run in the month, for one of these scopes or the parent of the category.
     *
     * @param  array<string, string>  $scopes
     * @return Builder<Budget>
     */
    private function budgets(string $month, array $scopes, ?string $parentId): Builder
    {
        return Budget::query()->in($month)->with('amounts')->where(function (Builder $any) use ($scopes, $parentId): void {
            foreach ($scopes as $type => $id) {
                $any->orWhere(fn (Builder $one) => $one->where('scope_type', $type)->whereIn('scope_id', array_filter([$id, $type === Budget::CATEGORY ? $parentId : null])));
            }
        });
    }

    /**
     * @param  list<Reached>  $found
     */
    private function raise(array $found, ?string $userId): void
    {
        foreach ($found as ['type' => $type, 'key' => $key, 'month' => $month, 'usage' => $usage]) {
            $subject = ['subject_type' => $type, 'subject_key' => $key, 'month_on' => $month === null ? null : Month::first($month)];
            // All of them at once, so that whoever hears of 80% finds that it is 100% already. Always in the same order: two that look at
            // the same moment wait for each other.
            DB::transaction(function () use ($type, $key, $month, $subject, $usage, $userId): void {
                foreach (collect($usage->passed())->sort() as $threshold) {
                    if ($userId !== null && BudgetAlert::query()->where([...$subject, 'threshold' => $threshold, 'for_user_id' => null])->exists()) {
                        continue;
                    }
                    $id = Str::lower((string) Str::ulid());
                    $row = [...$subject, 'id' => $id, 'workspace_id' => $this->context->requireId('Raising a budget alert'), 'threshold' => $threshold, 'for_user_id' => $userId, 'created_at' => now(), 'updated_at' => now()];
                    // Of two that look at the same moment the second one waits here, and then has nothing to add.
                    if (BudgetAlert::query()->insertOrIgnore($row) === 1) {
                        event(new BudgetThresholdReached($this->context->requireId(), $id, $type, $key, $month, $threshold, $userId));
                    }
                }
            });
        }
    }
}
