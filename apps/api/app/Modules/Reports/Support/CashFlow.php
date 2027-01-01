<?php

namespace App\Modules\Reports\Support;

use App\Modules\Accounts\Models\Account;
use App\Modules\Accounts\Support\AccountRules;
use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Currency\Support\Rate;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Models\TransactionLine;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * What the accounts a member sees had, what came in and went out, and what they have, for each month or week of a period.
 *
 * What came in, went out or moved counts with its `base_amount`, the worth of its own day, and an opening balance with the
 * rate of its day. What the accounts had and have is the balance itself, at the rate of the day it is of. The two do not
 * meet for another currency, so what is left between them is a number of its own, `rate_difference`: what the rates did to
 * the balances meanwhile, with the roundings, and a currency that has no rate on some of the days.
 *
 * It says nothing about the hidden side of a transfer: it is made of balances and moves this member sees, and a worth that
 * only the hidden side knows is in none of them (movesWithoutWorth()).
 *
 * What people lent, borrowed or paid back (NotCounted) is a pair of its own, `loans_in` and `loans_out`, by the lines that say
 * so: the rest of such a transaction is income or an expense.
 *
 * Moves between two of the accounts cancel out. The ones to and from any other account are numbers of their own.
 *
 * @phpstan-type Flow array<string, numeric-string>
 * @phpstan-type Changes array<string, array<string, numeric-string>>
 * @phpstan-type Foreign object{bucket: string|null, account_id: string, kind: string, currency: string, on: string, amount: string}
 * @phpstan-type RatesByDay array<string, array<string, Rate>>
 */
final class CashFlow
{
    /** What changes the balances, by the sign it does it with. */
    private const array SIGNS = ['opening_balances' => 1, 'income' => 1, 'expense' => -1, 'loans_in' => 1, 'loans_out' => -1, 'moved_in' => 1, 'moved_out' => -1];

    private const array NOTHING = ['opening_balances' => '0', 'income' => '0', 'expense' => '0', 'loans_in' => '0', 'loans_out' => '0', 'moved_in' => '0', 'moved_out' => '0'];

    /** The key of everything before the period. */
    private const string BEFORE = '';

    public function __construct(
        private readonly WorkspaceContext $context,
        private readonly ExchangeRates $exchange,
        private readonly RatesOfDays $rates,
        private readonly Sums $sums,
        private readonly NotCounted $notCounted,
    ) {}

    /**
     * @param  string|null  $accountId  only this account, already resolved through `visibleTo`
     * @return array{is_converted: bool, missing_currencies: list<string>, totals: array<string, Money>, buckets: list<array<string, Money|string|bool>>}
     */
    public function of(Period $period, Interval $interval, ?string $accountId = null): array
    {
        $isConverted = $this->accounts($accountId)->where('currency', '<>', $this->base())->exists();
        [$flows, $changes, $currencies] = $this->flows($period, $interval, $accountId);
        $opened = $this->openingBalances($period, $interval, $accountId);
        foreach ($opened as $row) {
            $currencies[$row->account_id] = $row->currency;
            $changes[(string) $row->bucket][$row->account_id] = bcadd($changes[(string) $row->bucket][$row->account_id] ?? '0', Sums::read($row->amount), 0);
        }

        // The day each balance is valued on. For one to come that is today, as in `GET /accounts`.
        $today = $this->exchange->today();
        $buckets = $period->buckets($interval);
        $days = [self::BEFORE => min($period->dayBefore(), $today)];
        foreach ($buckets as $bucket) {
            $days[$bucket->key] = min($bucket->to, $today);
        }

        // What has an amount and nothing that says what it was worth in the base currency on its day. What was before the
        // period is in the balance it starts with.
        $rows = [...array_filter($opened, fn (object $row): bool => $row->bucket !== null), ...($isConverted ? $this->movesWithoutWorth($period, $interval, $accountId) : [])];
        $wanted = array_map(fn (object $row): array => [$row->currency, $row->on], $rows);
        foreach (array_unique($currencies) as $currency) {
            foreach ($days as $day) {
                $wanted[] = [$currency, $day];
            }
        }
        $rates = $this->rates->in($this->base(), $wanted);

        $missing = [];
        foreach ($rows as $row) {
            $worth = self::worth(Sums::read($row->amount), $row->currency, $rates[$row->currency][$row->on] ?? null);
            if ($worth === null) {
                $missing[$row->currency] = true;

                continue;
            }
            $bucket = (string) $row->bucket;
            $flows[$bucket] ??= self::NOTHING;
            $flows[$bucket][$row->kind] = bcadd($flows[$bucket][$row->kind], $worth, 0);
        }

        $had = $changes[self::BEFORE] ?? [];
        $balance = $start = self::valued($had, $currencies, $days[self::BEFORE], $rates, $missing);
        $totals = self::NOTHING;
        $answers = [];
        foreach ($buckets as $bucket) {
            foreach ($changes[$bucket->key] ?? [] as $id => $change) {
                $had[$id] = bcadd($had[$id] ?? '0', $change, 0);
            }
            $flow = $flows[$bucket->key] ?? self::NOTHING;
            $end = self::valued($had, $currencies, $days[$bucket->key], $rates, $missing);
            $answers[] = [...$bucket->toArray(), ...$this->answer($balance, $flow, $end)];
            $balance = $end;
            foreach ($flow as $kind => $sum) {
                $totals[$kind] = bcadd($totals[$kind], $sum, 0);
            }
        }
        ksort($missing);

        return [
            'is_converted' => $isConverted,
            'missing_currencies' => array_keys($missing),
            'totals' => $this->answer($start, $totals, $balance),
            'buckets' => $answers,
        ];
    }

    /**
     * What the transactions did, by bucket: in the base currency, and to the balance of each account in its own. One query
     * for both, so they are about the same transactions whatever is being posted meanwhile.
     *
     * @return array{array<string, Flow>, Changes, array<string, string>} the last one is the currency of each account
     */
    private function flows(Period $period, Interval $interval, ?string $accountId): array
    {
        $rows = ManyRows::read(fn () => $this->entries($period, $interval, $accountId)
            ->addSelect(['account_id', 'currency'])
            ->selectRaw("sum(base_amount - handed) filter (where type = 'income')::text as income")
            ->selectRaw("sum(base_amount - handed) filter (where type = 'expense')::text as expense")
            ->selectRaw("sum(handed) filter (where type = 'income')::text as loans_in")
            ->selectRaw("sum(handed) filter (where type = 'expense')::text as loans_out")
            ->selectRaw("sum(base_amount) filter (where type = 'transfer' and is_outside and not is_unpriced and direction = 'in')::text as moved_in")
            ->selectRaw("sum(base_amount) filter (where type = 'transfer' and is_outside and not is_unpriced and direction = 'out')::text as moved_out")
            ->selectRaw("sum(case direction when 'in' then amount else -amount end)::text as change")
            ->groupBy('bucket', 'account_id', 'currency')
            ->get());

        $flows = $changes = $currencies = [];
        foreach ($rows as $row) {
            $bucket = (string) $row->bucket;
            $flows[$bucket] ??= self::NOTHING;
            foreach (['income', 'expense', 'loans_in', 'loans_out', 'moved_in', 'moved_out'] as $kind) {
                $flows[$bucket][$kind] = bcadd($flows[$bucket][$kind], Sums::read($row->{$kind}), 0);
            }
            $changes[$bucket][$row->account_id] = Sums::read($row->change);
            $currencies[$row->account_id] = $row->currency;
        }

        return [$flows, $changes, $currencies];
    }

    /**
     * Transfers whose worth only their other side knows, which this member does not see (Transaction::worthFor()): with it
     * they would learn the amount over there. What they see is the amount in their own account.
     *
     * @return list<Foreign>
     */
    private function movesWithoutWorth(Period $period, Interval $interval, ?string $accountId): array
    {
        /** @var list<Foreign> $rows */
        $rows = ManyRows::read(fn () => $this->entries($period, $interval, $accountId)
            ->where('is_unpriced', true)->whereNotNull('bucket')
            ->selectRaw("case direction when 'in' then 'moved_in' else 'moved_out' end as kind")
            ->selectRaw('account_id, currency, occurred_on as on, sum(amount)::text as amount')
            ->groupBy('bucket', 'account_id', 'direction', 'currency', 'occurred_on')
            ->get())->all();

        return $rows;
    }

    /**
     * @return list<Foreign>
     */
    private function openingBalances(Period $period, Interval $interval, ?string $accountId): array
    {
        /** @var list<Foreign> $rows */
        $rows = $this->accounts($accountId)->toBase()
            // An empty account is worth nothing in every currency, so it needs no rate.
            ->where('opening_balance_amount', '<>', 0)
            ->where('opening_on', '<=', $period->to)
            ->selectRaw('case when opening_on < ? then null else '.$interval->sql('opening_on').' end as bucket', [$period->from])
            ->selectRaw("'opening_balances' as kind, id as account_id, currency, opening_on as on, opening_balance_amount::text as amount")
            ->get()->all();

        return $rows;
    }

    /**
     * The posted transactions in the accounts until the end of the period, with the bucket each is in (null before the
     * period), how much of it only changed hands, whether it crosses the edge of the accounts, and whether its worth has to be kept
     * from this member.
     */
    private function entries(Period $period, Interval $interval, ?string $accountId): QueryBuilder
    {
        $userId = (string) $this->context->userId();
        // As `visibleTo` has it. The other side is read only to know whether it is hidden and which currency it is in.
        $isSeen = "(other.visibility = 'workspace' or other.owner_user_id = ?)";

        $transactions = Transaction::query()->visibleTo($userId)->posted()
            ->where('transactions.occurred_on', '<=', $period->to)
            ->when($accountId !== null, fn (Builder $query) => $query->where('transactions.account_id', $accountId))
            ->leftJoin('transactions as other', fn (JoinClause $join) => $join->on('other.transfer_group_id', '=', 'transactions.transfer_group_id')
                ->on('other.workspace_id', '=', 'transactions.workspace_id')
                ->on('other.id', '<>', 'transactions.id'))
            ->select(['transactions.account_id', 'transactions.type', 'transactions.direction', 'transactions.currency', 'transactions.occurred_on', 'transactions.amount', 'transactions.base_amount'])
            ->selectRaw('case when transactions.occurred_on < ? then null else '.$interval->sql('transactions.occurred_on').' end as bucket', [$period->from])
            ->selectRaw(
                "(transactions.currency <> ? and other.currency <> transactions.currency and (other.currency = ? or transactions.direction = 'in') and not {$isSeen}) is true as is_unpriced",
                [$this->base(), $this->base(), $userId],
            );
        // An account has no transfers with itself, so with one account every transfer crosses the edge.
        $accountId !== null ? $transactions->selectRaw('true as is_outside') : $transactions->selectRaw("{$isSeen} is not true as is_outside", [$userId]);

        $notCounted = $this->notCounted->ids();
        $notCounted === [] ? $transactions->selectRaw('0 as handed') : $transactions
            ->leftJoinSub(
                TransactionLine::query()->whereIn('category_id', $notCounted)->groupBy('transaction_id')->select('transaction_id')->selectRaw('sum(base_amount) as amount')->toBase(),
                'handed_over', 'handed_over.transaction_id', '=', 'transactions.id',
            )->selectRaw('coalesce(handed_over.amount, 0) as handed');

        return DB::query()->fromSub($transactions, 'entries')->select('bucket');
    }

    /**
     * @return Builder<Account>
     */
    private function accounts(?string $accountId): Builder
    {
        return Account::query()->visibleTo((string) $this->context->userId())
            ->when($accountId !== null, fn (Builder $accounts) => $accounts->whereKey($accountId));
    }

    /**
     * What balances come to on a day, with the rules AccountTotals has for `GET /accounts`, so that the two say the same
     * today: assets and debts of a currency are converted apart, an empty account needs no rate, and all of a currency
     * counts or nothing of it.
     *
     * @param  array<string, numeric-string>  $balances  by account
     * @param  array<string, string>  $currencies  by account
     * @param  RatesByDay  $rates
     * @param  array<string, true>  $missing  gets the currencies that are left out
     * @return numeric-string
     */
    private static function valued(array $balances, array $currencies, string $day, array $rates, array &$missing): string
    {
        $sums = [];
        foreach ($balances as $id => $balance) {
            if (($side = bccomp($balance, '0')) !== 0) {
                $sums[$currencies[$id]][$side] = bcadd($sums[$currencies[$id]][$side] ?? '0', $balance, 0);
            }
        }
        ksort($sums);

        $totals = [1 => '0', -1 => '0'];
        foreach ($sums as $currency => $sides) {
            $with = $totals;
            foreach ($sides as $side => $sum) {
                $worth = self::worth($sum, $currency, $rates[$currency][$day] ?? null);
                $with[$side] = bcadd($totals[$side], $worth ?? '0', 0);
                if ($worth === null || ! AccountRules::fits($with[$side])) {
                    $missing[$currency] = true;

                    continue 2;
                }
            }
            $totals = $with;
        }

        return Sums::add($totals);
    }

    /**
     * @param  numeric-string  $amount
     * @return numeric-string|null in the base currency, null without a rate or when it is too large
     */
    private static function worth(string $amount, string $currency, ?Rate $rate): ?string
    {
        if ($rate === null || ! AccountRules::fits($amount)) {
            return null;
        }
        try {
            $worth = (string) $rate->convert(Money::of((int) $amount, $currency))->amount;
        } catch (ApiException) {
            return null;
        }

        return AccountRules::fits($worth) ? $worth : null;
    }

    /**
     * @param  numeric-string  $start
     * @param  Flow  $flow
     * @param  numeric-string  $end
     * @return array<string, Money>
     */
    private function answer(string $start, array $flow, string $end): array
    {
        $counted = $start;
        foreach (self::SIGNS as $kind => $sign) {
            $counted = $sign > 0 ? bcadd($counted, $flow[$kind], 0) : bcsub($counted, $flow[$kind], 0);
        }

        return array_map($this->sums->money(...), ['start_balance' => $start, ...$flow, 'rate_difference' => bcsub($end, $counted, 0), 'end_balance' => $end]);
    }

    private function base(): string
    {
        return $this->context->requireWorkspace()->baseCurrency();
    }
}
