<?php

namespace App\Modules\Forecast\Contributors;

use App\Modules\Accounts\Support\AccountRules;
use App\Modules\Forecast\Contracts\ForecastContributor;
use App\Modules\Forecast\Support\Movement;
use App\Modules\Forecast\Support\Sum;
use App\Modules\Forecast\Support\Window;
use App\Modules\Goals\Models\Goal;
use App\Modules\Goals\Models\GoalContribution;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Transactions\Models\Transaction;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * What goals want, in two parts. First what was put aside already and is still in an account: it is not to be spent, but nothing moves. Then what each goal with a
 * day suggests to put aside, in the months that are left (`suggested_monthly` in goals.yaml). What is left of this month's part is wanted now, that of the others
 * on the 1st. What was put aside this month is taken off first, or a goal would ask for its part again right after it got it, and so is what waits to go to the
 * account of the goal, because the transfer counts already.
 */
final class GoalsContributor implements ForecastContributor
{
    public function __construct(private readonly WorkspaceContext $context) {}

    public function permission(): string
    {
        return 'goals.view';
    }

    public function movements(Window $window): iterable
    {
        if ($window->withGoals) {
            yield from $this->setAside($window);
            yield from $this->wanted($window);
        }
    }

    /**
     * By goal and account, until the goal is archived. Without a transaction the money is where the goal is kept, and in an account that counts when that is open.
     * With one it is where that brought it, so an expense keeps nothing. Ahead leaves out the accounts that do not count: what is in them is not in the balance.
     *
     * @return iterable<Movement>
     */
    private function setAside(Window $window): iterable
    {
        $account = 'case when paid.id is null then goal.account_id when paid.type = ? then arrived.account_id else paid.account_id end';
        $rows = GoalContribution::query()->counting()
            ->join('savings_goals as goal', 'goal.id', '=', 'goal_contributions.goal_id')
            ->leftJoin('transactions as paid', 'paid.id', '=', 'goal_contributions.transaction_id')
            ->leftJoin('transactions as arrived', fn ($join) => $join->on('arrived.transfer_group_id', '=', 'paid.transfer_group_id')->where('arrived.direction', Transaction::IN))
            ->whereNull('goal.deleted_at')->where('goal.status', '<>', Goal::ARCHIVED)
            ->where(fn (Builder $any) => $any->whereNull('paid.id')->orWhere('paid.type', '<>', Transaction::EXPENSE))
            ->groupBy('goal.id', 'goal.name', 'goal.currency')->groupByRaw('4', [])->orderBy('goal.id')
            ->toBase()->selectRaw("goal.id, goal.name, goal.currency, {$account} as account_id, least(sum(goal_contributions.amount), ?)::bigint as amount", [Transaction::TRANSFER, AccountRules::MAX_AMOUNT])
            ->get();

        foreach ($rows as $row) {
            yield new Movement(
                plannedOn: $window->today, amount: Money::of(-(int) $row->amount, $row->currency), group: Movement::GOALS, kind: 'goal', record: ['goal', $row->id], title: $row->name,
                accountId: $row->account_id, isSetAside: true,
            );
        }
    }

    /**
     * @return iterable<Movement>
     */
    private function wanted(Window $window): iterable
    {
        $month = CarbonImmutable::parse($window->today, 'UTC')->startOfMonth();
        $goals = Goal::query()->withSaved()->where('status', Goal::ACTIVE)->whereNotNull('target_on')
            ->withSum(['contributions as saved_this_month' => fn (Builder $contributions) => $contributions->scopes('counting')->where('contributed_on', '>=', $month->toDateString())], 'amount')
            ->orderBy('id')->get();
        // Two goals in one account share what is on its way there.
        $onTheWay = $this->onTheWay($window, $goals->pluck('account_id')->filter()->unique()->all());

        foreach ($goals as $goal) {
            $last = CarbonImmutable::parse((string) $goal->target_on, 'UTC');
            $months = self::monthsBetween($month, $last) + 1;
            $missing = $goal->target_amount - (int) $goal->saved;
            $set = [0 => (int) $goal->getAttribute('saved_this_month')];
            foreach ($onTheWay["{$goal->account_id} {$goal->currency}"] ?? [] as $on => $amount) {
                $taken = min($amount, max($missing, 0));
                $onTheWay["{$goal->account_id} {$goal->currency}"][$on] = $amount - $taken;
                $missing -= $taken;
                $number = min(self::monthsBetween($month, CarbonImmutable::parse($on, 'UTC')), $months - 1);
                $set[$number] = ($set[$number] ?? 0) + $taken;
            }
            for ($number = 0; $number < $months && $missing > 0; $number++) {
                $on = $number === 0 ? $window->today : $month->addMonths($number)->toDateString();
                if ($on > $window->until) {
                    break;
                }
                $still = array_sum($set);
                $left = $months - $number;
                $part = min(max(intdiv($missing + $still + $left - 1, $left) - ($set[$number] ?? 0), 0), $missing);
                $missing -= $part;
                unset($set[$number]);
                if ($part > 0) {
                    yield new Movement(plannedOn: $on, amount: Money::of(-$part, $goal->currency), group: Movement::GOALS, kind: 'goal', record: ['goal', $goal->id], title: $goal->name);
                }
            }
        }
    }

    /**
     * The pending transfers to the accounts of goals, by account with currency and by day, the first one first. Only to those that do not count: to another one the transfer
     * takes nothing off, and neither for a member who does not see that it waits.
     *
     * @param  array<int, string>  $accountIds
     * @return array<string, array<string, int>>
     */
    private function onTheWay(Window $window, array $accountIds): array
    {
        $accountIds = array_diff($accountIds, $window->accountIds);
        if ($accountIds === [] || ! $this->context->can('transactions.view')) {
            return [];
        }
        $found = [];
        foreach (TransactionsContributor::waiting($window)->where('type', Transaction::TRANSFER)->where('direction', Transaction::IN)->whereIn('account_id', $accountIds)
            ->orderBy('occurred_on')->get() as $transaction) {
            $to = "{$transaction->account_id} {$transaction->currency}";
            $found[$to][$transaction->occurred_on] = Sum::of($found[$to][$transaction->occurred_on] ?? 0, $transaction->amount->amount);
        }

        return $found;
    }

    /** From the month of one day to that of another, 0 when that is over. */
    private static function monthsBetween(CarbonImmutable $from, CarbonImmutable $to): int
    {
        return max(($to->year - $from->year) * 12 + $to->month - $from->month, 0);
    }
}
