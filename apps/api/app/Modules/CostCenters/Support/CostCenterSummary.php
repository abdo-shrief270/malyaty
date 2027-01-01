<?php

namespace App\Modules\CostCenters\Support;

use App\Modules\Categories\Models\Category;
use App\Modules\CostCenters\Models\AssetLog;
use App\Modules\CostCenters\Models\CostCenter;
use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Reports\Support\ManyRows;
use App\Modules\Reports\Support\Period;
use App\Modules\Reports\Support\PostedLines;
use App\Modules\Reports\Support\ReportFilters;
use App\Modules\Reports\Support\Sums;
use App\Modules\Transactions\Models\Transaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;

/**
 * What a cost center cost in a period and what it burnt, as far as the acting member sees the expenses.
 *
 * @phpstan-type CategoryCost array{category: Category|null, amount: Money}
 */
final class CostCenterSummary
{
    public function __construct(
        private readonly PostedLines $lines,
        private readonly Sums $sums,
        private readonly ExchangeRates $rates,
        private readonly WorkspaceContext $context,
    ) {}

    /**
     * @param  Period|null  $period  null for this year
     * @return array{period: Period, cost: Money, months: int, average_per_month: Money, categories: list<CategoryCost>, fuel: FuelUse, cost_per_km: Money|null}
     */
    public function of(CostCenter $costCenter, ?Period $period): array
    {
        $today = $this->rates->today();
        $year = substr($today, 0, 4);
        $period ??= new Period("{$year}-01-01", "{$year}-12-31");

        $amounts = $this->byCategory($costCenter, $period);
        $cost = $this->sums->money(Sums::add($amounts));
        $months = self::months($period, $today);
        $fuel = $this->fuel($costCenter, $period);
        $perKm = $fuel->costPerKm();

        return [
            'period' => $period,
            'cost' => $cost,
            'months' => $months,
            'average_per_month' => $cost->ratio(1, $months),
            'categories' => $this->categories($amounts),
            'fuel' => $fuel,
            'cost_per_km' => $perKm === null ? null : $this->sums->money($perKm),
        ];
    }

    /**
     * @return array<string, numeric-string> by the id of the category, '' for none
     */
    private function byCategory(CostCenter $costCenter, Period $period): array
    {
        $rows = ManyRows::read(fn () => $this->lines->in($period, new ReportFilters(type: Transaction::EXPENSE))
            ->where('transaction_lines.cost_center_id', $costCenter->id)->toBase()
            ->groupBy('transaction_lines.category_id')
            ->select('transaction_lines.category_id')
            ->selectRaw('sum(transaction_lines.base_amount)::text as amount')
            ->get());
        $amounts = [];
        foreach ($rows as $row) {
            $amounts[(string) $row->category_id] = Sums::read($row->amount);
        }

        return $amounts;
    }

    /**
     * @param  array<string, numeric-string>  $amounts
     * @return list<CategoryCost>
     */
    private function categories(array $amounts): array
    {
        $categories = Category::query()->whereKey(array_filter(array_keys($amounts)))->get()->keyBy('id');
        $ids = array_map(strval(...), array_keys($amounts));
        usort($ids, fn (string $one, string $other): int => bccomp($amounts[$other], $amounts[$one]) ?: $one <=> $other);

        return array_map(fn (string $id): array => ['category' => $categories->get($id), 'amount' => $this->sums->money($amounts[$id])], $ids);
    }

    /** The calendar months it touches, and of one that is not over only those that have begun. */
    private static function months(Period $period, string $today): int
    {
        $until = $period->from <= $today ? min($period->to, $today) : $period->to;
        [$fromYear, $fromMonth] = array_map(intval(...), explode('-', $period->from));
        [$year, $month] = array_map(intval(...), explode('-', $until));

        return ($year - $fromYear) * 12 + $month - $fromMonth + 1;
    }

    private function fuel(CostCenter $costCenter, Period $period): FuelUse
    {
        $logs = fn (): Builder => AssetLog::query()->where('asset_logs.cost_center_id', $costCenter->id)->whereNotNull('fuel_liters');
        // The stretch that ends first in the period begins with the last full tank before it.
        $start = $logs()->where('is_full_tank', true)->whereNotNull('odometer')->where('logged_on', '<', $period->from)->max('logged_on') ?? $period->from;
        $rows = $logs()->whereBetween('logged_on', [$start, $period->to])->orderBy('logged_on')->orderBy('id')->toBase()
            ->get(['id', 'logged_on', 'odometer', 'fuel_liters', 'is_full_tank']);
        // Within a day as they were written down. Those with an odometer take their places by it, so that no way is negative.
        $read = $rows->whereNotNull('odometer')->sortBy([['logged_on', 'asc'], ['odometer', 'asc'], ['id', 'asc']])->values();
        $rows = $rows->map(fn (object $row): object => $row->odometer === null ? $row : $read->shift());
        $costs = $rows->isEmpty() ? [] : $this->fuelCosts($costCenter, $start, $period->to);

        $fills = [];
        foreach ($rows as $row) {
            $fills[] = ['day' => $row->logged_on, 'odometer' => $row->odometer, 'litres' => $row->fuel_liters, 'is_full' => $row->is_full_tank, 'cost' => $costs[$row->id] ?? null];
        }

        return FuelUse::of($fills, $period->from);
    }

    /**
     * What the fills cost that have an expense which counts and which the acting member sees: its lines in the category for fuel
     * or below it, or all of them for this cost center when it has none of these.
     *
     * @return array<string, numeric-string> by the id of the log
     */
    private function fuelCosts(CostCenter $costCenter, string $from, string $to): array
    {
        $isFuel = fn ($categories) => $categories->where('default_key', 'fuel');
        $fuel = Category::query()->where($isFuel)->orWhereHas('parent', $isFuel)->pluck('id')->all();
        $rows = ManyRows::read(fn () => Transaction::query()->visibleTo((string) $this->context->userId())->posted()->where('transactions.type', Transaction::EXPENSE)
            ->join('asset_logs', fn (JoinClause $join) => $join->on('asset_logs.transaction_id', '=', 'transactions.id')->on('asset_logs.workspace_id', '=', 'transactions.workspace_id'))
            ->join('transaction_lines', fn (JoinClause $join) => $join->on('transaction_lines.transaction_id', '=', 'transactions.id')->on('transaction_lines.workspace_id', '=', 'transactions.workspace_id'))
            ->where('asset_logs.cost_center_id', $costCenter->id)->whereBetween('asset_logs.logged_on', [$from, $to])
            ->where('transaction_lines.cost_center_id', $costCenter->id)->toBase()
            ->groupBy('asset_logs.id')
            ->select('asset_logs.id')
            ->selectRaw('coalesce(sum(transaction_lines.base_amount) filter (where transaction_lines.category_id = any(?)), sum(transaction_lines.base_amount))::text as cost', ['{'.implode(',', $fuel).'}'])
            ->get());

        $costs = [];
        foreach ($rows as $row) {
            $costs[$row->id] = Sums::read($row->cost);
        }

        return $costs;
    }
}
