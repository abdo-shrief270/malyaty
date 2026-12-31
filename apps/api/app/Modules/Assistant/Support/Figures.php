<?php

namespace App\Modules\Assistant\Support;

use App\Modules\Ai\Support\SpokenMoney;
use App\Modules\Kernel\Money\Money;

/**
 * Every number that Claude was given, to check what it wrote against: one that is not among them it worked out or made up.
 */
final class Figures
{
    /** Keys whose text somebody wrote. A number in a name is part of the name, never a figure. */
    public const array NAMES = ['name', 'title', 'contact'];

    /** "3 thousand" and "1.2k" say an amount that cannot be found, with a number that may be there for another reason. */
    private const string SHORTENED = '/\d\s?(?:[km]\b|thousand|million|billion|ألف|الف|آلاف|الاف|مليون|ملايين|مليار)/iu';

    /** @var array<string, Money> as ModelView writes them */
    private array $amounts = [];

    /** @var array<string, true> */
    private array $numbers = [];

    /** @var list<string> those with a number in them */
    private array $names = [];

    /** @param  array<string, mixed>  $facts  with amounts as the API answers them */
    public function __construct(array $facts, private readonly SpokenMoney $money)
    {
        $this->collect($facts);
        usort($this->names, fn (string $one, string $other): int => mb_strlen($other) <=> mb_strlen($one));
    }

    /** An amount written as it was given, such as "1500.50 EGP". */
    public function find(mixed $amount): ?Money
    {
        return is_string($amount) ? $this->amounts[str_replace(',', '', trim($amount))] ?? null : null;
    }

    /** Whether every number in a text was given. */
    public function allow(string $text): bool
    {
        foreach ($this->names as $name) {
            $text = (string) preg_replace('/(?<![\p{N}.,])'.preg_quote($name, '/').'(?![\p{N}])/u', ' ', $text);
        }
        $text = self::plain($text);

        // A digit of a script that is not read here, or a sign such as "½".
        return preg_match('/[^\P{N}0-9]/u', $text) === 0 && preg_match(self::SHORTENED, $text) === 0
            && array_diff_key(array_flip(self::numbersIn($text)), $this->numbers) === [];
    }

    /** @param  array<array-key, mixed>  $facts */
    private function collect(array $facts): void
    {
        foreach ($facts as $key => $value) {
            if (is_array($value) && count($value) === 2 && is_int($value['amount'] ?? null) && is_string($value['currency'] ?? null)) {
                $money = Money::fromArray($value);
                $written = $this->money->write($money);
                $this->amounts["{$written} {$money->currency}"] = $money;
                $this->add($written);
            } elseif (is_array($value)) {
                $this->collect($value);
            } elseif (in_array($key, self::NAMES, true)) {
                if (is_string($value) && preg_match('/\p{L}/u', $value) === 1 && preg_match('/\p{N}/u', $value) === 1) {
                    $this->names[] = $value;
                }
            } elseif (is_int($value) || is_string($value)) {
                $this->add((string) $value);
            }
        }
    }

    private function add(string $text): void
    {
        $this->numbers += array_fill_keys(self::numbersIn($text), true);
    }

    /** With the digits and signs of Arabic and Persian as 0-9, "," and ".". */
    private static function plain(string $text): string
    {
        return strtr($text, [
            ...array_combine(mb_str_split('٠١٢٣٤٥٦٧٨٩'), array_map(strval(...), range(0, 9))), ...array_combine(mb_str_split('۰۱۲۳۴۵۶۷۸۹'), array_map(strval(...), range(0, 9))),
            '٬' => ',', '٫' => '.', '٪' => '%',
        ]);
    }

    /**
     * Without signs, separators and zeros that change nothing: "-1,500.50" is 1500.5. A percentage is another number than the
     * same one without "%".
     *
     * @return list<string>
     */
    private static function numbersIn(string $text): array
    {
        preg_match_all('/(\d+(?:,\d{3}(?!\d))*)(?:\.(\d+))?\s?(%?)/', $text, $found, PREG_SET_ORDER);

        return array_map(function (array $number): string {
            $whole = ltrim(str_replace(',', '', $number[1]), '0');
            $decimals = rtrim($number[2], '0');

            return ($whole === '' ? '0' : $whole).($decimals === '' ? '' : '.'.$decimals).$number[3];
        }, $found);
    }
}
