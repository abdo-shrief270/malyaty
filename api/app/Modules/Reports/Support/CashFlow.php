<?php

namespace App\Modules\Reports\Support;

use App\Modules\Accounts\Models\Account;
use App\Modules\Accounts\Support\AccountRules;
use App\Modules\Currency\Support\Rate;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Transactions\Models\Transaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * What the accounts a member sees had, what came in and went out, and what they have, for each month or week of a period.
 *
 * Everything counts with its `base_amount`, the worth of its own day, and an opening balance with the rate of its day. So a
 * bucket always starts with what the one before ended with, and in the base currency the end is the balance itself. For
 * another currency it is not: that would need a line for what the rates did.
 *
 * Moves between two of the accounts cancel out. The ones to and from any other account are numbers of their own.
 *
 * @phpstan-type Flow array<string, numeric-string>
 * @phpstan-type Foreign object{bucket: string|null, kind: string, currency: string, on: string, amount: string}
 */
final class CashFlow
{
    /** What changes the balances, by the sign it does it with. */
    private const array SIGNS = ['opening_balances' => 1, 'income' => 1, 'expense' => -1, 'moved_in' => 1, 'moved_out' => -1];

    private const array NOTHING = ['opening_balances' => '0', 'income' => '0', 'expense' => '0', 'moved_in' => '0', 'moved_out' => '0'];

    /** The key of everything before the period. */
    private const string BEFORE = '';

    public function __construct(
        private readonly WorkspaceContext $context,
        private readonly RatesOfDays $rates,
        private readonly Sums $sums,
    ) {}

    /**
     * @param  string|null  $accountId  only this account, already resolved through `visibleTo`
     * @return array{is_converted: bool, missing_currencies: list<string>, totals: array<string, Money>, buckets: list<array<string, Money|string|bool>>}
     */
    public function of(Period $period, Interval $interval, ?string $accountId = null): array
    {
        $isConverted = $this->accounts($accountId)->where('currency', '<>', $this->base())->exists();
        $flows = $this->flows($period, $interval, $accountId);

        // What has an amount and nothing that says what it was worth in the base currency on its day.
        $rows = [...$this->openingBalances($period, $interval, $accountId), ...($isConverted ? $this->movesWithoutWorth($period, $interval, $accountId) : [])];
        $rates = $this->rates->in($this->base(), array_map(fn (object $row): array => [$row->currency, $row->on], $rows));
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
        ksort($missing);

        $balance = $start = self::after('0', $flows[self::BEFORE] ?? self::NOTHING);
        $totals = self::NOTHING;
        $buckets = [];
        foreach ($period->buckets($interval) as $bucket) {
            $flow = $flows[$bucket->key] ?? self::NOTHING;
            $buckets[] = [...$bucket->toArray(), ...$this->answer($balance, $flow)];
            $balance = self::after($balance, $flow);
            foreach ($flow as $kind => $sum) {
                $totals[$kind] = bcadd($totals[$kind], $sum, 0);
            }
        }

        return [
            'is_converted' => $isConverted,
            'missing_currencies' => array_keys($missing),
            'totals' => $this->answer($start, $totals),
            'buckets' => $buckets,
        ];
    }

    /**
     * What the transactions did, by bucket.
     *
     * @return array<string, Flow>
     */
    private function flows(Period $period, Interval $interval, ?string $accountId): array
    {
        $rows = $this->entries($period, $interval, $accountId)
            ->selectRaw("sum(base_amount) filter (where type = 'income')::text as income")
            ->selectRaw("sum(base_amount) filter (where type = 'expense')::text as expense")
            ->selectRaw("sum(base_amount) filter (where type = 'transfer' and is_outside and not is_unpriced and direction = 'in')::text as moved_in")
            ->selectRaw("sum(base_amount) filter (where type = 'transfer' and is_outside and not is_unpriced and direction = 'out')::text as moved_out")
            ->groupBy('bucket')
            ->get();

        $flows = [];
        foreach ($rows as $row) {
            $flows[(string) $row->bucket] = [
                'opening_balances' => '0',
                'income' => Sums::read($row->income),
                'expense' => Sums::read($row->expense),
                'moved_in' => Sums::read($row->moved_in),
                'moved_out' => Sums::read($row->moved_out),
            ];
        }

        return $flows;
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
        $rows = $this->entries($period, $interval, $accountId)
            ->where('is_unpriced', true)
            ->selectRaw("case direction when 'in' then 'moved_in' else 'moved_out' end as kind")
            ->selectRaw('currency, occurred_on as on, sum(amount)::text as amount')
            ->groupBy('bucket', 'direction', 'currency', 'occurred_on')
            ->get()->all();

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
            ->selectRaw("'opening_balances' as kind, currency, opening_on as on, sum(opening_balance_amount)::text as amount")
            ->groupBy('currency', 'opening_on')
            ->get()->all();

        return $rows;
    }

    /**
     * The posted transactions in the accounts until the end of the period, with the bucket each is in (null before the
     * period), whether it crosses the edge of the accounts, and whether its worth has to be kept from this member.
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
                // Not `=`: see PostedLines.
                ->whereRaw('other.workspace_id is not distinct from transactions.workspace_id')
                ->on('other.id', '<>', 'transactions.id'))
            ->select(['transactions.type', 'transactions.direction', 'transactions.currency', 'transactions.occurred_on', 'transactions.amount', 'transactions.base_amount'])
            ->selectRaw('case when transactions.occurred_on < ? then null else '.$interval->sql('transactions.occurred_on').' end as bucket', [$period->from])
            ->selectRaw(
                "(transactions.currency <> ? and other.currency <> transactions.currency and (other.currency = ? or transactions.direction = 'in') and not {$isSeen}) is true as is_unpriced",
                [$this->base(), $this->base(), $userId],
            );
        // An account has no transfers with itself, so with one account every transfer crosses the edge.
        $accountId !== null ? $transactions->selectRaw('true as is_outside') : $transactions->selectRaw("{$isSeen} is not true as is_outside", [$userId]);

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
     * @param  numeric-string  $amount
     * @return numeric-string|null in the base currency, null without a rate or when it is too large to convert
     */
    private static function worth(string $amount, string $currency, ?Rate $rate): ?string
    {
        if ($rate === null || ! AccountRules::fits($amount)) {
            return null;
        }
        try {
            return (string) $rate->convert(Money::of((int) $amount, $currency))->amount;
        } catch (ApiException) {
            return null;
        }
    }

    /**
     * @param  numeric-string  $balance
     * @param  Flow  $flow
     * @return numeric-string
     */
    private static function after(string $balance, array $flow): string
    {
        foreach (self::SIGNS as $kind => $sign) {
            $balance = $sign > 0 ? bcadd($balance, $flow[$kind], 0) : bcsub($balance, $flow[$kind], 0);
        }

        return $balance;
    }

    /**
     * @param  numeric-string  $start
     * @param  Flow  $flow
     * @return array<string, Money>
     */
    private function answer(string $start, array $flow): array
    {
        return array_map($this->sums->money(...), ['start_balance' => $start, ...$flow, 'end_balance' => self::after($start, $flow)]);
    }

    private function base(): string
    {
        return $this->context->requireWorkspace()->baseCurrency();
    }
}
