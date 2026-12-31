<?php

namespace App\Modules\Assistant\Support;

use App\Modules\Currency\Models\Currency;
use App\Modules\Currency\Support\Currencies;

/** Finds the currencies that a text names, in English and Arabic: "EGP", "$", "pounds", "جنيه مصري". */
final class CurrencyWords
{
    /**
     * What people say for short, in the plain letters of Figures::plain(), and the word in a currency's name that tells which
     * ones it may be. "Pounds" are Egyptian, British or others.
     */
    private const array SHORT = [
        'pounds?|£|جنيه(?:ات|ا|ين)?|جم|ج' => '/pound|جنيه/iu',
        'dollars?|\$|دولار(?:ات|ا|ين)?' => '/dollar/iu',
        'dinars?|دينار(?:ا|ين)?|دنانير' => '/dinar/iu',
        'dirhams?|درهم(?:ا|ين)?|دراهم' => '/dirham/iu',
        'riyals?|rials?|ريال(?:ات|ا|ين)?' => '/riy?al/iu',
        'liras?|ليره|ليرات|ليرتين' => '/lira|ليرة/iu',
        'euros?|يورو(?:هات)?' => '/euro/iu',
        'francs?|فرنك(?:ات|ا|ين)?' => '/franc/iu',
        'rupees?|روبي(?:ه|ات)' => '/rupee/iu',
        // A hundredth or so of an amount. We give none.
        'piast(?:er|re)s?|cents?|fils|halalas?|قرش(?:ا|ين)?|قروش|سنت(?:ات|ا)?|فلس|هلله|هللات|مليم(?:ات)?' => null,
    ];

    /** @var array<string, string>|null pattern => codes with "|" between them */
    private ?array $patterns = null;

    public function __construct(private readonly Currencies $currencies) {}

    /**
     * Puts "¤EGP¤" in the place of each, or "¤EGP|GBP¤" when it can be one of several.
     *
     * @param  string  $text  as Figures::plain() leaves it
     */
    public function mark(string $text): string
    {
        $text = str_replace('¤', ' ', $text);
        foreach ($this->patterns ??= $this->patterns() as $pattern => $codes) {
            $text = (string) preg_replace($pattern, " ¤{$codes}¤ ", $text);
        }

        return $text;
    }

    /** @return array<string, string> the exact ones first */
    private function patterns(): array
    {
        $all = $this->currencies->all();
        $patterns = [];
        $signs = ['L\.?E\.?' => ['EGP']];
        foreach ($all as $code => $currency) {
            $names = array_map(fn (string $name): string => preg_quote(Figures::plain($name), '/'), [$currency->name, $currency->name_ar]);
            // A code is in capitals: "all" and "try" are words.
            $patterns[self::pattern("(?i:{$names[0]}s?|{$names[1]})|{$code}")] = $code;
            foreach (array_unique([$currency->symbol, $currency->symbol_ar]) as $sign) {
                // "KM" and "lei" are too much like other words, and "$" and "£" are said for more than one.
                if (preg_match('/[^\p{L}\s]/u', $sign) === 1 && ! in_array($sign, ['$', '£'], true)) {
                    $signs[preg_quote(rtrim(Figures::plain($sign), '.'), '/').'\.?'][] = $code;
                }
            }
        }
        foreach ($signs as $sign => $codes) {
            $patterns[self::pattern($sign)] = implode('|', $codes);
        }
        foreach (self::SHORT as $words => $name) {
            $codes = $name === null ? [] : array_keys(array_filter($all, fn (Currency $one): bool => preg_match($name, $one->name.' '.$one->name_ar) === 1));
            $patterns[self::pattern("(?i:{$words})")] = implode('|', $codes);
        }

        return $patterns;
    }

    /** A whole word, also with what Arabic writes on to its front, and not in a mark that is there already. */
    private static function pattern(string $words): string
    {
        return '/(?<![\p{L}¤|])(?:[وبلفك]?(?:ال|لل))?(?:'.$words.')(?![\p{L}¤|])/u';
    }
}
