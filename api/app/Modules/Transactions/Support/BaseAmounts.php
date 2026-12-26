<?php

namespace App\Modules\Transactions\Support;

use App\Modules\Accounts\Support\AccountRules;
use App\Modules\Currency\Support\Currencies;
use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Currency\Support\Rate;
use App\Modules\Currency\Support\RateNumber;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Transactions\Models\Transaction;

/**
 * `base_amount`, `fx_rate` and the typed rate of a transaction, by the rules in the README of Currency. Both values come
 * from one Rate, never one from the other, because `fx_rate` is rounded.
 */
final class BaseAmounts
{
    public function __construct(
        private readonly WorkspaceContext $context,
        private readonly ExchangeRates $rates,
        private readonly Currencies $currencies,
    ) {}

    /**
     * Gives the transaction its amount, with what that is in the base currency. `amount` and `occurred_on` of the row
     * still are the old ones when this is called.
     *
     * @param  array{rate: string, per: string}|null|false  $typed  a rate somebody typed; null takes a typed one off;
     *                                                              false when the request says nothing about it
     */
    public function give(Transaction $transaction, Money $amount, string $day, array|null|false $typed): void
    {
        $base = $this->base();
        $isOld = $transaction->exists;
        $sameCurrency = $isOld && $transaction->currency === $amount->currency;

        if ($amount->currency === $base) {
            if ($typed !== null && $typed !== false) {
                throw Refused::field('fx_typed', 'rate_not_needed', ['currency' => $base]);
            }
            $this->fill($transaction, $amount, $amount, '1.00000000', null);

            return;
        }

        $kept = $sameCurrency ? self::typedOf($transaction) : null;
        if ($typed === false || ($typed === null && $kept === null)) {
            $isAsked = false;
            $typed = $kept;
        } else {
            $isAsked = true;
        }

        if ($typed !== null) {
            $rate = $this->typed($amount->currency, $base, $typed);
            $this->fill($transaction, $amount, $rate->convert($amount), $rate->rate, $typed);
        } elseif ($sameCurrency && ! $isAsked && $transaction->occurred_on === $day) {
            // The rate stays. The base amount too when nothing changed, whatever the rate of that day is by now.
            $old = $transaction->amount;
            $this->fill($transaction, $amount, $amount->equals($old)
                ? $transaction->inBase()
                : $this->rates->reconvert($amount, $old, $transaction->inBase(), $transaction->fx_rate, $day), $transaction->fx_rate, null);
        } else {
            $rate = $this->rates->rate($amount->currency, $base, $day);
            $this->fill($transaction, $amount, $rate->convert($amount), $rate->rate, null);
        }
    }

    /**
     * Gives both sides of a transfer their amounts and one base amount: that of the side in the base currency, else that of
     * the outgoing one.
     *
     * @param  array{rate: string, per: string}|null|false  $typed  of the outgoing side, as in give()
     */
    public function giveBoth(Transaction $out, Transaction $in, Money $sent, Money $received, string $day, array|null|false $typed): void
    {
        $base = $this->base();
        if ($sent->currency === $received->currency) {
            $this->give($out, $sent, $day, $typed);
            $this->fill($in, $received, $out->inBase(), $out->fx_rate, self::typedOf($out));

            return;
        }
        if ($sent->currency !== $base && $received->currency !== $base) {
            $this->give($out, $sent, $day, $typed);
            $this->fill($in, $received, $out->inBase(), $this->implied($received, $out->inBase()), null);

            return;
        }
        if ($typed !== null && $typed !== false) {
            throw Refused::field('fx_typed', 'rate_from_amounts');
        }
        $worth = $sent->currency === $base ? $sent : $received;
        foreach ([[$out, $sent], [$in, $received]] as [$side, $amount]) {
            $this->fill($side, $amount, $worth, $amount->currency === $base ? '1.00000000' : $this->implied($amount, $worth), null);
        }
    }

    /**
     * @return array{rate: string, per: string}|null as it was typed: without the zeros the column adds
     */
    public static function typedOf(Transaction $transaction): ?array
    {
        if ($transaction->fx_typed === null || $transaction->fx_typed_per === null) {
            return null;
        }
        $rate = $transaction->fx_typed;

        return ['rate' => str_contains($rate, '.') ? rtrim(rtrim($rate, '0'), '.') : $rate, 'per' => $transaction->fx_typed_per];
    }

    /**
     * @param  array{rate: string, per: string}|null  $typed
     */
    private function fill(Transaction $transaction, Money $amount, Money $worth, string $fxRate, ?array $typed): void
    {
        // More than a client can hold, as for a balance.
        if (! AccountRules::fits((string) $worth->amount)) {
            throw ApiException::unprocessable('amount_out_of_range', __('multi_currency::errors.amount_out_of_range'), ['currency' => $worth->currency]);
        }
        $transaction->amount = $amount;
        $transaction->base_amount = $worth->amount;
        $transaction->fx_rate = $fxRate;
        $transaction->fx_typed = $typed === null ? null : bcadd(self::number($typed['rate']), '0', RateNumber::DECIMALS);
        $transaction->fx_typed_per = $typed['per'] ?? null;
    }

    /**
     * @param  array{rate: string, per: string}  $typed
     */
    private function typed(string $currency, string $base, array $typed): Rate
    {
        if (! in_array($typed['per'], [$currency, $base], true)) {
            throw Refused::field('fx_typed', 'rate_of_other_currency', ['currency' => $currency, 'base' => $base]);
        }

        return $this->rates->typed($currency, $base, $typed['rate'], $typed['per']);
    }

    /** The rate two amounts stand for, at the eight decimals of the column. */
    private function implied(Money $amount, Money $worth): string
    {
        $units = fn (Money $money): string => bcdiv((string) $money->amount, bcpow('10', (string) $this->currencies->minorUnit($money->currency)), RateNumber::DECIMALS);
        $rate = Rate::quotient($units($worth), $units($amount));

        // One pound for a million dollars: a mistake, and nothing the column can hold.
        return RateNumber::inRange($rate) ? $rate : throw Refused::field('received', 'transfer_rate_impossible');
    }

    private function base(): string
    {
        return $this->context->requireWorkspace()->baseCurrency();
    }

    /** @return numeric-string */
    private static function number(string $rate): string
    {
        return is_numeric($rate) ? $rate : '0';
    }
}
