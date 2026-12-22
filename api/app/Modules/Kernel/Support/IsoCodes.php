<?php

namespace App\Modules\Kernel\Support;

use ResourceBundle;

/**
 * Whether a code is a real ISO 4217 currency or ISO 3166 country, by the ICU data that ships with PHP's intl
 * extension. For validation: a code that only looks right (`ZZZ`, `QQ`) is refused before it is stored.
 */
final class IsoCodes
{
    /** Codes ICU lists that are no currency or country: "no currency", "unknown region". */
    private const array PLACEHOLDERS = ['XXX', 'XTS', 'ZZ'];

    public static function isCurrency(mixed $code): bool
    {
        return self::listed('ICUDATA-curr', 'Currencies', $code, 3);
    }

    public static function isCountry(mixed $code): bool
    {
        return self::listed('ICUDATA-region', 'Countries', $code, 2);
    }

    private static function listed(string $bundle, string $table, mixed $code, int $length): bool
    {
        if (! is_string($code) || preg_match('/^[A-Z]{'.$length.'}$/', $code) !== 1 || in_array($code, self::PLACEHOLDERS, true)) {
            return false;
        }

        $data = ResourceBundle::create('en', $bundle, true);
        $entries = $data instanceof ResourceBundle ? $data->get($table) : null;

        return $entries instanceof ResourceBundle && $entries->get($code) !== null;
    }
}
