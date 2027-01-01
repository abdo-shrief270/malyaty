<?php

namespace App\Modules\Forecast\Support;

use App\Modules\Accounts\Models\Account;
use App\Modules\Accounts\Support\AccountTotals;
use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Forecast\Models\ForecastSettings;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use LogicException;

/**
 * Puts together what the acting member has and what is expected, for safe-to-spend, the forecast, what-if and the calendar. It is the one place that says which
 * accounts and which movements count.
 */
final class Ahead
{
    public function __construct(
        private readonly WorkspaceContext $context,
        private readonly ForecastContributors $contributors,
        private readonly AccountTotals $totals,
        private readonly ExchangeRates $rates,
    ) {}

    /** The same day some months from now, or the last one of a shorter month. */
    public function dayIn(int $months): string
    {
        return CarbonImmutable::parse($this->rates->today(), 'UTC')->addMonthsNoOverflow($months)->toDateString();
    }

    /**
     * @param  string  $until  Y-m-d, included
     */
    public function until(string $until): Outlook
    {
        $userId = $this->context->userId() ?? throw new LogicException('A forecast is made for a member, and nobody acts here.');
        [$today, $base, $settings] = [$this->rates->today(), $this->context->requireWorkspace()->baseCurrency(), ForecastSettings::current()];
        $accounts = self::accounts($userId);
        // What is there is for who may see the accounts. What is to come has its own permissions.
        $totals = $this->context->can('accounts.view') ? $this->totals->of($accounts) : null;
        /** @var list<string> $accountIds */
        $accountIds = $accounts->pluck('id')->all();

        $movements = $until < $today ? [] : $this->contributors->movements(
            new Window($userId, $today, $until, $accountIds, cardInFull: $settings->card_payment === ForecastSettings::FULL, withGoals: $settings->with_goals),
        );
        [$movements, $missing] = $this->valued($this->withoutOwnTransfers($movements, $accountIds), $accountIds, $base);
        // The day first, then what was planned first. The last one only keeps the order the same each time.
        usort($movements, fn (Movement $a, Movement $b) => [$a->on($today), $a->plannedOn, $a->record] <=> [$b->on($today), $b->plannedOn, $b->record]);

        $missing = array_values(array_unique([...$totals['missing_currencies'] ?? [], ...$missing]));
        sort($missing);

        return new Outlook($today, $until, $base, $totals['net']->amount ?? 0, $movements, $accountIds, $missing);
    }

    /**
     * What each amount is worth in the base currency today. Those without a rate are left out and their currencies named.
     *
     * @template TKey of array-key
     *
     * @param  array<TKey, Money>  $amounts
     * @return array{array<TKey, int>, list<string>}
     */
    public function worth(array $amounts): array
    {
        $base = $this->context->requireWorkspace()->baseCurrency();
        $currencies = array_values(array_unique(array_map(fn (Money $money) => $money->currency, $amounts)));
        $rates = array_diff($currencies, [$base]) === [] ? [] : $this->rates->against($base, $currencies);
        $worth = $missing = [];
        foreach ($amounts as $key => $money) {
            if ($money->currency === $base) {
                $worth[$key] = $money->amount;

                continue;
            }
            try {
                $worth[$key] = isset($rates[$money->currency]) ? Sum::of($rates[$money->currency]->convert($money)->amount) : throw ApiException::unprocessable('exchange_rate_missing');
            } catch (ApiException) {
                // No rate, or more than an integer holds.
                $missing[$money->currency] = $money->currency;
            }
        }

        return [$worth, array_values($missing)];
    }

    /**
     * The money a person can spend from. A credit card is none, whatever its account says: paying it is a movement.
     *
     * @return Builder<Account>
     */
    private static function accounts(string $userId): Builder
    {
        return Account::query()->visibleTo($userId)->where('is_archived', false)->where('include_in_safe_to_spend', true)->where('type', '<>', Account::CREDIT_CARD);
    }

    /**
     * Of a transfer only the side that brings money into the accounts that count or takes it out. One between two of them changes nothing.
     *
     * @param  list<Movement>  $movements
     * @param  list<string>  $accountIds
     * @return list<Movement>
     */
    private function withoutOwnTransfers(array $movements, array $accountIds): array
    {
        $counts = fn (Movement $movement): bool => in_array($movement->accountId, $accountIds, true);
        $sides = array_count_values(array_map(fn (Movement $movement) => (string) $movement->transferId, array_filter($movements, fn (Movement $movement) => $movement->transferId !== null && $counts($movement))));

        return array_values(array_filter($movements, fn (Movement $movement) => $movement->transferId === null || ($counts($movement) && $sides[$movement->transferId] === 1)));
    }

    /**
     * @param  list<Movement>  $movements
     * @param  list<string>  $accountIds
     * @return array{list<Movement>, list<string>}
     */
    private function valued(array $movements, array $accountIds, string $base): array
    {
        [$worth, $missing] = $this->worth(array_map(fn (Movement $movement) => $movement->amount, $movements));
        $isCounted = array_fill_keys($accountIds, true);

        return [array_map(fn (Movement $movement, int $key) => $movement->valued(
            $worth[$key] ?? null,
            isset($worth[$key]) && ($movement->accountId === null || isset($isCounted[$movement->accountId])),
        ), $movements, array_keys($movements)), $missing];
    }
}
