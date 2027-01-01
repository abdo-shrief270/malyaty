<?php

namespace App\Modules\Notifications\Support;

use App\Modules\Currency\Support\Currencies;
use App\Modules\Kernel\Money\Money;

/** An amount in an email, with Latin digits and as the app shows it (apps/web/app/utils/money.ts). */
final class Amounts
{
    /** "EGP 1,250.50", in Arabic "1,250.50 ج.م". Decimals only when there are some. */
    public static function say(Money $money, string $sign = ''): string
    {
        $currencies = app(Currencies::class);
        $decimals = $currencies->minorUnit($money->currency);
        $digits = str_pad((string) abs($money->amount), $decimals + 1, '0', STR_PAD_LEFT);
        $minor = $decimals === 0 ? '' : substr($digits, -$decimals);
        $major = (string) preg_replace('/\B(?=(\d{3})+$)/', ',', $decimals === 0 ? $digits : substr($digits, 0, -$decimals));
        $number = ($money->isNegative() ? '-' : $sign).$major.(trim($minor, '0') === '' ? '' : ".{$minor}");
        if (app()->getLocale() !== 'ar') {
            return "{$money->currency} {$number}";
        }

        // The number and a symbol like "US$" keep their order inside Arabic.
        $symbol = (string) preg_replace('/^[^\p{Arabic}]+$/u', "\u{2066}$0\u{2069}", rtrim($currencies->all()[$money->currency]->symbol_ar, '.'));

        return "\u{2066}{$number}\u{2069} {$symbol}";
    }
}
