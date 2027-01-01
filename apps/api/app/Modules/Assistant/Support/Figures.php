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

    /** "1.2k" and "5 bn" say an amount that cannot be found, with a number that may be there for another reason. */
    private const string SHORTENED = '/\d\s?(?:[kmbt]|mm|[mbt]n|[mb]ln|mil|mio|grand|lakh|crore|dozen|ك|م)(?!\p{L})/iu';

    /** So does "5 003", which is also a 5 and a 3. */
    private const string SPACED = '/\d[\s\'’_·]+\d{3}(?!\d)/u';

    /**
     * A hundred and more in words, which cannot be looked up at all: "five thousand", "خمسميه", "ألفين". In the letters of
     * plain(). Smaller ones are in too many everyday phrases. With its article "الميه" is water.
     */
    private const string IN_WORDS = '/hundred|thousand|million|billion|trillion|(?<!\p{L})grand(?! total|\p{L})|مليون|ملايين|مليار|بليون|بلايين|تري?ليون'
        .'|(?<!\p{L})[وفبل]{0,2}(?:ميه|ميت|(?:ال|ل)?(?:'.self::THREE_TO_TEN.'و?\s?(?:ميه|ميت|مئه|مئت|مائه|مائت|مايه)|مئه|مائه|مئت[اي]ن?|مائت[اي]ن?|ميت[اي]ن|ميات|مئات'
        .'|الف|الف[اي]ن?|(?:'.self::THREE_TO_TEN.')?(?:الاف|تلاف)|ستلاف|الوف))(?!\p{L})/iu';

    private const string THREE_TO_TEN = '(?:ثلاث|تلات|تلت|تلا|اربع|ربع|خمس|ست|سبع|ثماني?|تماني?|تمن|تسع|عشر)';

    /** A number, as number() reads it. */
    private const string NUMBER = '(\d+(?:,\d{3}(?!\d))*)(?:\.(\d+))?\s?(%?)';

    /** What CurrencyWords::mark() leaves. */
    private const string CURRENCY = '¤([A-Z|]*)¤';

    /** @var array<string, Money> as ModelView writes them */
    private array $amounts = [];

    /** @var array<string, array<string, true>> with the currencies of each, "" for one that is no amount */
    private array $numbers = [];

    /** @var list<string> those that would not pass, or not be found */
    private array $names = [];

    /** @param  array<string, mixed>  $facts  with amounts as the API answers them */
    public function __construct(array $facts, private readonly SpokenMoney $money, private readonly CurrencyWords $currencyWords)
    {
        $this->collect($facts);
        usort($this->names, fn (string $one, string $other): int => mb_strlen($other) <=> mb_strlen($one));
    }

    /** An amount written as it was given, such as "1500.50 EGP", or "1500 EGP" for "1500.00 EGP". */
    public function find(mixed $amount): ?Money
    {
        return is_string($amount) ? $this->amounts[self::withoutZeros(str_replace(',', '', trim($amount)))] ?? null : null;
    }

    private static function withoutZeros(string $amount): string
    {
        return (string) preg_replace('/\.0+(?=\s|$)/', '', $amount);
    }

    /** Whether every number in a text was given, with the currency it is given with here. */
    public function allow(string $text): bool
    {
        foreach ($this->names as $name) {
            $text = (string) preg_replace('/(?<![\p{N}.,])'.preg_quote($name, '/').'(?![\p{N}])/u', ' ', $text);
        }
        $text = self::plain($text);

        // A digit of a script that is not read here, or a sign such as "½".
        foreach (['/[^\P{N}0-9]/u', self::SHORTENED, self::SPACED, self::IN_WORDS] as $unreadable) {
            if (preg_match($unreadable, $text) === 1) {
                return false;
            }
        }

        return $this->allowNumbers($this->currencyWords->mark($text));
    }

    /** Each number belongs to the currency right behind it, or else right before it, or else one or two words behind it. */
    private function allowNumbers(string $text): bool
    {
        $isOurs = true;
        $patterns = [
            '/'.self::NUMBER.'[\s()\/:–-]*'.self::CURRENCY.'/u' => fn (array $found): bool => $this->has($found, $found[4]),
            '/'.self::CURRENCY.'[\s():–−+-]*'.self::NUMBER.'/u' => fn (array $found): bool => $this->has(array_slice($found, 1), $found[1]),
            // "5 days in pounds" is about days.
            '/'.self::NUMBER.'(?:\s+\p{L}+){1,2}\s+'.self::CURRENCY.'/u' => fn (array $found): bool => $this->has($found, '') || $this->has($found, $found[4]),
            '/'.self::NUMBER.'/u' => fn (array $found): bool => isset($this->numbers[self::number($found)]),
        ];
        foreach ($patterns as $pattern => $isGiven) {
            $text = (string) preg_replace_callback($pattern, function (array $found) use ($isGiven, &$isOurs): string {
                $isOurs = $isOurs && $isGiven($found);

                return ' ; ';
            }, $text);
        }

        return $isOurs;
    }

    /**
     * @param  array<int, string>  $found  what NUMBER matched
     * @param  string  $currencies  with "|" between them, "" for none
     */
    private function has(array $found, string $currencies): bool
    {
        return array_intersect_key($this->numbers[self::number($found)] ?? [], array_flip(explode('|', $currencies))) !== [];
    }

    /** @param  array<array-key, mixed>  $facts */
    private function collect(array $facts): void
    {
        foreach ($facts as $key => $value) {
            if (is_array($value) && count($value) === 2 && is_int($value['amount'] ?? null) && is_string($value['currency'] ?? null)) {
                $money = Money::fromArray($value);
                $written = $this->money->write($money);
                $this->amounts[self::withoutZeros("{$written} {$money->currency}")] = $money;
                $this->add($written, $money->currency);
            } elseif (is_array($value)) {
                $this->collect($value);
            } elseif (in_array($key, self::NAMES, true)) {
                // One that is only "Thousand" or "24" could stand for a figure.
                if (is_string($value) && preg_match('/\p{L}/u', $value) === 1 && (preg_match('/\p{N}/u', $value) === 1 || (preg_match('/\S\s+\S/u', $value) === 1 && preg_match(self::IN_WORDS, self::plain($value)) === 1))) {
                    $this->names[] = $value;
                }
            } elseif (is_int($value) || is_string($value)) {
                $this->add((string) $value);
            }
        }
    }

    private function add(string $text, string $currency = ''): void
    {
        preg_match_all('/'.self::NUMBER.'/u', self::plain($text), $found, PREG_SET_ORDER);
        foreach ($found as $number) {
            $this->numbers[self::number($number)][$currency] = true;
        }
    }

    /**
     * In one way of writing: without vowel signs and what cannot be seen, with one letter for those that people mix up, the
     * digits and signs of Arabic and Persian as 0-9, "," and ".", and "percent" as "%".
     */
    public static function plain(string $text): string
    {
        $text = strtr((string) preg_replace('/[\p{Cf}\x{0640}\x{064B}-\x{0652}\x{0670}]/u', '', $text), [
            ...array_combine(mb_str_split('٠١٢٣٤٥٦٧٨٩'), array_map(strval(...), range(0, 9))), ...array_combine(mb_str_split('۰۱۲۳۴۵۶۷۸۹'), array_map(strval(...), range(0, 9))),
            '٬' => ',', '٫' => '.', '٪' => '%', 'أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ة' => 'ه', 'ى' => 'ي',
        ]);

        return (string) preg_replace('/(?<!\p{L})(?:per\s?cent(?:age points?)?|pct|(?:ب|في?\s)ال(?:ميه|مئه|مائه))(?!\p{L})/iu', '%', $text);
    }

    /**
     * Without signs, separators and zeros that change nothing: "-1,500.50" is 1500.5. A percentage is another number than the
     * same one without "%".
     *
     * @param  array<int, string>  $found  what NUMBER matched
     */
    private static function number(array $found): string
    {
        $whole = ltrim(str_replace(',', '', $found[1]), '0');
        $decimals = rtrim($found[2], '0');

        return ($whole === '' ? '0' : $whole).($decimals === '' ? '' : '.'.$decimals).$found[3];
    }
}
