<?php

namespace App\Modules\Budgets\Support;

use App\Modules\Budgets\Http\Resources\BudgetResource;
use App\Modules\Budgets\Models\Budget;
use App\Modules\Budgets\Models\BudgetAlert;
use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Kernel\Money\Money;
use App\Modules\Reports\Support\Sums;
use BcMath\Number;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;

/**
 * What the endpoints and the widget answer about a month, for the acting member: `BudgetStatus`, `EnvelopesResponse` and `BudgetsWidget`
 * in the contract.
 */
final class MonthStatus
{
    private const int ROWS_IN_WIDGET = 5;

    public function __construct(
        private readonly BudgetBook $book,
        private readonly Spending $spending,
        private readonly LimitStatus $limits,
        private readonly EnvelopeStatus $envelopes,
        private readonly GroupStatus $groups,
        private readonly ExchangeRates $rates,
        private readonly Sums $sums,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function status(string $month): array
    {
        $now = $this->read($month);
        $groups = $now['groups'];

        return [
            'month' => $month,
            'mode' => $now['mode']->mode,
            'income' => $this->money($now['read']->income($month)),
            'expense' => $this->money($now['read']->spent($month)),
            ...$this->total($now),
            'budgets' => array_values($now['budgets']->map(fn (Budget $budget): array => [
                'budget' => new BudgetResource($budget),
                ...$this->usage($now['limits'][$budget->id]),
            ])->all()),
            'percentage' => $groups === null ? null : [
                'has_income' => $groups->income > 0,
                'groups' => array_map(fn (string $group): array => [
                    'group' => $group,
                    'target_percent' => $groups->targets[$group],
                    ...$this->usage($groups->usages[$group]),
                    'spending' => $this->money(Usage::sum($groups->spending[$group] ?? [])),
                    'set_aside' => match (true) {
                        $group !== GroupStatus::SAVINGS => $this->money(new Number(0)),
                        $groups->setAside === null => null,
                        default => $this->money($groups->setAside),
                    },
                    'categories' => $this->byCategory($groups->spending[$group] ?? [], $now['categories']),
                ], array_keys($groups->targets)),
                'without_group' => [
                    'spent' => $this->money(Usage::sum($groups->spending[''] ?? [])),
                    'categories' => $this->byCategory($groups->spending[''] ?? [], $now['categories']),
                ],
                'unconverted_currencies' => $groups->unconverted,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function envelopes(string $month): array
    {
        $mode = $this->book->require(HeldMode::ENVELOPES, $month);
        $categories = ExpenseCategories::read();
        $envelopes = $this->envelopes->in($month, $mode, $categories);
        $ids = array_map(strval(...), array_keys($envelopes->usages));
        usort($ids, fn (string $one, string $other): int => $categories->position($one) <=> $categories->position($other));

        return [
            'month' => $month,
            'since' => $mode->since,
            'income' => $this->money($envelopes->read->income($month)),
            'from_before' => $this->money($envelopes->fromBefore),
            'allotted' => $this->money($envelopes->allotted()),
            'to_allot' => $this->money($envelopes->toAllot()),
            'envelopes' => array_map(fn (string $id): array => [
                'category' => $categories->data($id), 'rollover' => $envelopes->rollovers[$id], ...$this->usage($envelopes->usages[$id]),
            ], $ids),
            'without_envelope' => [
                'spent' => $this->money(Usage::sum($envelopes->without)),
                'left' => $this->money(-1 * Usage::sum($envelopes->without)),
                'categories' => $this->byCategory($envelopes->without, $categories),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function widget(): array
    {
        $month = $this->book->month();
        $now = $this->read($month);
        /** @var list<array{string, string, Usage}> $rows the type, the id, and what is spent */
        $rows = [];
        foreach ($now['budgets'] as $budget) {
            $rows[] = [$budget->scope_type, (string) $budget->scope_id, $now['limits'][$budget->id]];
        }
        foreach ($now['envelopes']->usages ?? [] as $id => $usage) {
            $rows[] = [Budget::CATEGORY, (string) $id, $usage];
        }
        foreach ($now['groups']->usages ?? [] as $group => $usage) {
            $rows[] = [Budget::GROUP, $group, $usage];
        }
        $closeness = fn (array $row): int => $row[2]->percent() ?? ($row[2]->spent > 0 ? PHP_INT_MAX : -1);
        usort($rows, fn (array $one, array $other): int => $closeness($other) <=> $closeness($one) ?: $one[1] <=> $other[1]);

        return [
            'month' => $month,
            'mode' => $now['mode']->mode,
            ...$this->total($now),
            'rows' => array_map(fn (array $row): array => [
                'type' => $row[0], 'id' => $row[1], 'category' => $now['categories']->data($row[1]), ...$this->usage($row[2]),
            ], array_slice($rows, 0, self::ROWS_IN_WIDGET)),
        ];
    }

    /**
     * What is spent of everything that holds in a month, for what BudgetAlert names.
     *
     * @return array<string, array<string, Usage>> by the type and the key of the subject
     */
    public function usages(string $month): array
    {
        $now = $this->read($month);

        return [BudgetAlert::BUDGET => $now['limits'], BudgetAlert::ENVELOPE => $now['envelopes']->usages ?? [], BudgetAlert::GROUP => $now['groups']->usages ?? []];
    }

    /**
     * Everything about a month, with one query for what was spent by category, whatever the mode.
     *
     * @return array{month: string, mode: HeldMode, categories: ExpenseCategories, budgets: Collection<int, Budget>, limits: array<string, Usage>, envelopes: Envelopes|null, groups: Groups|null, read: MonthlySpending}
     */
    private function read(string $month): array
    {
        $mode = $this->book->modeIn($month);
        $categories = ExpenseCategories::read();
        $budgets = Budget::query()->ofScopes()->in($month)->with(Budget::SHOWN)
            ->when($mode->mode !== HeldMode::LIMITS, fn ($query) => $query->where('scope_type', '<>', Budget::CATEGORY))
            ->orderBy('scope_type')->orderBy('id')->get()
            ->sortBy(fn (Budget $budget): int => $budget->isOfCategory() ? $categories->position((string) $budget->scope_id) : PHP_INT_MAX)->values();

        $envelopes = $mode->mode === HeldMode::ENVELOPES ? $this->envelopes->in($month, $mode, $categories) : null;
        $read = $envelopes->read ?? $this->spending->months($this->limits->readFrom($budgets, $month, $mode), $month);

        return [
            'month' => $month, 'mode' => $mode, 'categories' => $categories, 'budgets' => $budgets, 'read' => $read,
            'limits' => $this->limits->in($month, $budgets, $mode, $categories, $read),
            'envelopes' => $envelopes,
            'groups' => $mode->mode === HeldMode::PERCENTAGE ? $this->groups->in($month, $categories, $read) : null,
        ];
    }

    /**
     * What all of it comes to, and what that leaves for each day.
     *
     * @param  array{month: string, categories: ExpenseCategories, mode: HeldMode, budgets: Collection<int, Budget>, limits: array<string, Usage>, envelopes: Envelopes|null, groups: Groups|null, ...}  $now
     * @return array{days_left: int|null, total: array<string, mixed>|null, per_day: Money|null}
     */
    private function total(array $now): array
    {
        $today = $this->rates->today();
        $daysLeft = $now['month'] === Month::of($today) ? (int) CarbonImmutable::parse($today, 'UTC')->diffInDays(Month::last($now['month'])) + 1 : null;

        // The limit of a sub-category is inside that of its parent.
        $limited = $now['budgets']->filter(fn (Budget $budget): bool => $budget->isOfCategory())->pluck('id', 'scope_id');
        $total = match ($now['mode']->mode) {
            HeldMode::LIMITS => Usage::total($limited->reject(fn (string $id, string $categoryId): bool => $limited->has((string) $now['categories']->parentOf($categoryId)))
                ->map(fn (string $id): Usage => $now['limits'][$id])),
            HeldMode::ENVELOPES => Usage::total($now['envelopes']->usages ?? []),
            HeldMode::PERCENTAGE => $now['groups']?->total(),
            default => null,
        };

        return [
            'days_left' => $daysLeft,
            'total' => $total?->toArray($this->sums),
            'per_day' => $total === null || $daysLeft === null ? null : $this->money(new Number(bcdiv((string) max($total->left(), new Number(0)), (string) $daysLeft, 0))),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function usage(Usage $usage): array
    {
        return [...$usage->toArray($this->sums), 'thresholds_passed' => $usage->passed()];
    }

    /**
     * @param  array<string, Number>  $spent  by category, '' for none
     * @return list<array{category: array<string, mixed>|null, spent: Money}>
     */
    private function byCategory(array $spent, ExpenseCategories $categories): array
    {
        uksort($spent, fn (string $one, string $other): int => $spent[$other] <=> $spent[$one] ?: $one <=> $other);

        return array_map(fn (string $id): array => ['category' => $categories->data($id), 'spent' => $this->money($spent[$id])], array_keys($spent));
    }

    private function money(Number $amount): Money
    {
        return $this->sums->money((string) $amount);
    }
}
