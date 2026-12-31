<?php

namespace App\Modules\Ai\Support;

use App\Modules\Currency\Support\Currencies;
use App\Modules\Kernel\Money\Money;

/**
 * Amounts as people and the model write them, "1500.50" with a currency beside it, to and from Money. The model never sees
 * minor units: it would mix them up.
 */
final class SpokenMoney
{
    /** Whole digits of an amount. More would pass what a balance can hold. */
    private const int DIGITS = 12;

    public function __construct(private readonly Currencies $currencies) {}

    /** Null when it is no amount, when the currency is unknown, or when it has more decimals than the currency. */
    public function parse(mixed $amount, mixed $currency): ?Money
    {
        $amount = is_int($amount) ? (string) $amount : $amount;
        if (! is_string($amount) || ! is_string($currency) || ! $this->currencies->exists($currency)) {
            return null;
        }
        if (preg_match('/\A(-?)(\d{1,'.self::DIGITS.'})(?:\.(\d+))?\z/', str_replace([',', ' '], '', $amount), $parts) !== 1) {
            return null;
        }
        $places = $this->currencies->minorUnit($currency);
        $decimals = rtrim($parts[3] ?? '', '0');
        if (strlen($decimals) > $places) {
            return null;
        }

        return Money::of((int) ($parts[1].$parts[2].str_pad($decimals, $places, '0')), $currency);
    }

    /** "-1500.50" */
    public function write(Money $money): string
    {
        $places = $this->currencies->minorUnit($money->currency);

        return bcdiv((string) $money->amount, bcpow('10', (string) $places), $places);
    }
}
