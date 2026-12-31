<?php

namespace App\Modules\Invoicing\Support;

use App\Modules\Currency\Support\Currencies;
use App\Modules\Kernel\Money\Money;
use Carbon\CarbonImmutable;

/** Amounts, days and typed text as an invoice shows them in its language, with Latin digits everywhere. */
final class Display
{
    /**
     * What is left of a longer word goes on the next line. Up to here the template keeps a word in one piece, and makes it
     * smaller when the page is too narrow: an IBAN or an address is copied from the PDF as it was typed.
     */
    private const int WORD = 64;

    private const string RIGHT_TO_LEFT = '/[\p{Arabic}\p{Hebrew}]/u';

    /** "20,000", and with decimals only when there are some: "1,250.50". As the app does it (apps/web/app/utils/money.ts). */
    public static function number(int $amount, string $currency): string
    {
        $decimals = app(Currencies::class)->minorUnit($currency);
        $digits = str_pad((string) abs($amount), $decimals + 1, '0', STR_PAD_LEFT);
        $minor = $decimals === 0 ? '' : substr($digits, -$decimals);
        $major = (string) preg_replace('/\B(?=(\d{3})+$)/', ',', $decimals === 0 ? $digits : substr($digits, 0, -$decimals));

        return ($amount < 0 ? '-' : '').$major.(trim($minor, '0') === '' ? '' : ".{$minor}");
    }

    /** What stands for the currency: the code, and in Arabic its short name without the last dot. */
    public static function currency(string $code, string $language): string
    {
        return $language === 'ar' ? rtrim(app(Currencies::class)->all()[$code]->symbol_ar, '.') : $code;
    }

    /** "EGP 20,000", and in Arabic the currency after the number. */
    public static function money(Money $money, string $language): string
    {
        $number = self::number($money->amount, $money->currency);
        $currency = self::currency($money->currency, $language);

        // "US$" inside Arabic would read "$US". This one is for the mail: the PDF says direction without marks.
        return $language === 'ar' ? "{$number} ".preg_replace('/^[^\p{Arabic}]+$/u', "\u{2066}$0\u{2069}", $currency) : "{$currency} {$number}";
    }

    /** "December 31, 2026" or "31 ديسمبر 2026". */
    public static function day(string $day, string $language): string
    {
        return CarbonImmutable::parse($day)->settings(['locale' => $language])->isoFormat($language === 'ar' ? 'D MMMM YYYY' : 'MMMM D, YYYY');
    }

    /**
     * Typed text as lines for the PDF. Each runs in the direction of its own first letter, whatever the invoice is in, and
     * the parts of a phone or account number keep their order inside Arabic. No mark is put into the text for that: whoever
     * copies it would get the mark, too. Together the runs of a line are what was typed.
     *
     * @return list<array{dir: 'ltr'|'rtl', runs: list<string>}> every second run is from left to right
     */
    public static function lines(?string $text): array
    {
        // Marks that somebody pasted along would turn around what follows.
        $text = (string) preg_replace('/[\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', (string) $text);
        $text = (string) preg_replace('/(?:(?!\s)\X){'.self::WORD.'}(?=\S)/u', "$0\n", $text);
        $lines = array_map(trim(...), explode("\n", str_replace(["\r\n", "\r"], "\n", $text)));

        return array_values(array_map(self::line(...), array_filter($lines, fn (string $line): bool => $line !== '')));
    }

    /**
     * @return array{dir: 'ltr'|'rtl', runs: list<string>}
     */
    private static function line(string $line): array
    {
        // Said here and not left to the renderer, which looks for the first letter outside of the runs below.
        $isArabic = preg_match('/\p{L}/u', $line, $letter) === 1 && preg_match(self::RIGHT_TO_LEFT, $letter[0]) === 1;

        return ['dir' => $isArabic ? 'rtl' : 'ltr', 'runs' => match (true) {
            $isArabic => self::latinRuns($line),
            // Arabic words in it have to stay together with what is between them.
            preg_match(self::RIGHT_TO_LEFT, $line) === 1 => [$line],
            default => preg_split('/(\S+)/u', $line, flags: PREG_SPLIT_DELIM_CAPTURE) ?: [$line],
        }];
    }

    /**
     * Runs of Latin letters and numbers, with what stands between them, keep their order inside Arabic: "+20 100 123 4567",
     * "AB-12/2026", "1,500 USD", "(v2.0)".
     *
     * @return list<string> every second one is such a run
     */
    private static function latinRuns(string $text): array
    {
        $sign = '\p{Latin}0-9';
        $between = '\x20-\x27\x2A-\x7E'.$sign; // all of ASCII but the brackets, which come in pairs
        $brackets = "\\([{$between}]*\\)";

        return preg_split("/((?:(?<!\S)[+$#@-])?(?:[{$sign}]|{$brackets})(?:[{$between}]|{$brackets})*(?<=[{$sign}%$)]))/u", $text, flags: PREG_SPLIT_DELIM_CAPTURE) ?: [$text];
    }
}
