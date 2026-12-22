<?php

namespace App\Modules\Contacts\Support;

use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;

/**
 * Amounts in several currencies as one total in the base currency, at today's rates. A list of dues has to be shown also
 * when a currency has no rate, so its amounts are left out and it is named.
 */
final class BaseTotals
{
    public function __construct(private readonly ExchangeRates $rates, private readonly WorkspaceContext $context) {}

    /**
     * @template TKey of string
     *
     * @param  array<TKey, list<Money>>  $groups  amounts to add up, by the name of their total
     * @return array{totals: array<TKey, Money>, is_converted: bool, unconverted_currencies: list<string>}
     */
    public function of(array $groups): array
    {
        $base = $this->context->requireWorkspace()->baseCurrency();
        $currencies = array_values(array_unique(array_map(fn (Money $money) => $money->currency, array_merge(...array_values($groups)))));
        sort($currencies);
        $rates = $this->rates->against($base, $currencies);

        $totals = array_map(fn () => 0, $groups);
        $isConverted = false;
        $unconverted = [];
        foreach ($currencies as $currency) {
            $sums = $totals;
            try {
                foreach ($groups as $name => $amounts) {
                    foreach ($amounts as $money) {
                        if ($money->currency === $currency) {
                            $sums[$name] = self::add($sums[$name], isset($rates[$currency]) ? $rates[$currency]->convert($money)->amount : null);
                        }
                    }
                }
            } catch (ApiException) {
                // Either no rate, or more than an integer holds. In all totals or in none.
                $unconverted[] = $currency;

                continue;
            }
            $totals = $sums;
            $isConverted = $isConverted || $currency !== $base;
        }

        return [
            'totals' => array_map(fn (int $total) => Money::of($total, $base), $totals),
            'is_converted' => $isConverted,
            'unconverted_currencies' => $unconverted,
        ];
    }

    private static function add(int $sum, ?int $amount): int
    {
        return $amount !== null && $amount <= PHP_INT_MAX - $sum ? $sum + $amount : throw ApiException::unprocessable('amount_out_of_range');
    }
}
