<?php

namespace App\Modules\Accounts\Support;

use App\Modules\Accounts\Models\Account;
use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Currency\Support\Rate;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Database\Eloquent\Builder;

/**
 * What accounts come to in the workspace's base currency, at today's rates: assets and debts apart, by the sign of each
 * balance and not by the type of the account. Three queries at most, whatever the number of accounts.
 */
final class AccountTotals
{
    public function __construct(private readonly WorkspaceContext $context, private readonly ExchangeRates $rates) {}

    /**
     * @param  Builder<Account>  $accounts  what to add up, already read through `visibleTo`
     * @return array{assets: Money, debts: Money, net: Money, is_converted: bool, rates_on: string|null, missing_currencies: list<string>}
     */
    public function of(Builder $accounts): array
    {
        $base = $this->context->requireWorkspace()->baseCurrency();
        // An empty account is worth nothing in every currency, so it needs no rate.
        $sums = (clone $accounts)->toBase()
            ->where('current_balance_amount', '<>', 0)
            ->groupBy('currency')
            ->orderBy('currency')
            ->select('currency')
            ->selectRaw('coalesce(sum(current_balance_amount) filter (where current_balance_amount > 0), 0)::text as assets')
            ->selectRaw('coalesce(sum(current_balance_amount) filter (where current_balance_amount < 0), 0)::text as debts')
            ->get();

        $foreign = array_values(array_diff($sums->pluck('currency')->all(), [$base]));
        $rates = $foreign === [] ? [] : $this->rates->against($base, $foreign);

        $assets = $debts = '0';
        $days = $missing = [];
        foreach ($sums as $sum) {
            $rate = $rates[$sum->currency] ?? null;
            $known = $rate !== null || $sum->currency === $base;
            $withAssets = $known ? self::added($assets, $sum->assets, $sum->currency, $rate) : null;
            $withDebts = $known ? self::added($debts, $sum->debts, $sum->currency, $rate) : null;
            // All of a currency or nothing of it.
            if ($withAssets === null || $withDebts === null) {
                $missing[] = $sum->currency;

                continue;
            }
            [$assets, $debts] = [$withAssets, $withDebts];
            if ($rate?->rateOn !== null) {
                $days[] = $rate->rateOn;
            }
        }

        $assets = Money::of((int) $assets, $base);
        $debts = Money::of((int) $debts, $base);

        return [
            'assets' => $assets,
            'debts' => $debts,
            // One is above zero and the other below, so this fits.
            'net' => $assets->plus($debts),
            'is_converted' => $days !== [],
            'rates_on' => $days === [] ? null : min($days),
            'missing_currencies' => $missing,
        ];
    }

    /**
     * The total with an amount of another currency in it, or null when that is more than a client can hold.
     *
     * @param  numeric-string  $total
     * @param  numeric-string  $amount
     * @return numeric-string|null
     */
    private static function added(string $total, string $amount, string $currency, ?Rate $rate): ?string
    {
        if (! AccountRules::fits($amount)) {
            return null;
        }
        $money = Money::of((int) $amount, $currency);
        try {
            $money = $rate?->convert($money) ?? $money;
        } catch (ApiException) {
            return null;
        }
        $total = bcadd($total, (string) $money->amount, 0);

        return AccountRules::fits($total) ? $total : null;
    }
}
