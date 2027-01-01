<?php

namespace App\Modules\Reports\Files;

use App\Modules\Currency\Support\Currencies;
use App\Modules\Kernel\Money\Money;
use Carbon\CarbonImmutable;

/** Amounts and days in a file, in the language of the app and with Latin digits everywhere. */
final class Words
{
    public function __construct(private readonly Currencies $currencies) {}

    /** 1050 piastres are `10.50`: what a spreadsheet reads as a number, never made into a float. */
    public function decimal(Money $money): string
    {
        $decimals = $this->decimals($money->currency);
        $digits = str_pad((string) abs($money->amount), $decimals + 1, '0', STR_PAD_LEFT);

        return ($money->amount < 0 ? '-' : '').($decimals === 0 ? $digits : substr($digits, 0, -$decimals).'.'.substr($digits, -$decimals));
    }

    /** "20,000", and with decimals only when there are some: "1,250.50". As the app shows it. */
    public function amount(Money $money): string
    {
        [$major, $minor] = [...explode('.', $this->decimal($money)), ''];

        return preg_replace('/\B(?=(\d{3})+$)/', ',', $major).(trim($minor, '0') === '' ? '' : ".{$minor}");
    }

    public function decimals(string $currency): int
    {
        return $this->currencies->minorUnit($currency);
    }

    /** The code, and in Arabic its short name when that is Arabic. */
    public function currency(string $code): string
    {
        $symbol = rtrim($this->currencies->all()[$code]->symbol_ar, '.');

        return app()->getLocale() === 'ar' && preg_match('/^\p{Arabic}/u', $symbol) === 1 ? $symbol : $code;
    }

    /** "December 31, 2026" or "31 ديسمبر 2026". */
    public function day(string $day): string
    {
        $locale = app()->getLocale();

        return CarbonImmutable::parse($day, 'UTC')->settings(['locale' => $locale])->isoFormat($locale === 'ar' ? 'D MMMM YYYY' : 'MMMM D, YYYY');
    }

    /** 3425 is `34.25`, in percent. */
    public static function percent(int $share, int $decimals = 2): string
    {
        return bcround(bcdiv((string) $share, '100', 2), $decimals);
    }

    /** What a spreadsheet would run as a formula: names and notes can come from other people. */
    public static function looksLikeFormula(string $text): bool
    {
        return preg_match('/^\s*[=+\-@＝＋－＠]|^[\t\r\n]/u', $text) === 1;
    }
}
