<?php

namespace App\Modules\Feedback\Support;

use App\Modules\Kernel\Http\Middleware\SetLocale;

/** The page somebody wrote from, as a name of the page and nothing about them: `/app/accounts/:id`. */
final class AppPage
{
    public const int MAX = 100;

    /**
     * Without the language in front, without the query, and with `:id` for every part that is not a plain word: an id, a month,
     * the token of an invitation.
     */
    public static function clean(string $path): string
    {
        $parts = array_values(array_filter(explode('/', (string) preg_replace('/[?#].*/s', '', $path)), fn (string $part): bool => $part !== ''));
        if (in_array($parts[0] ?? null, SetLocale::LOCALES, true)) {
            array_shift($parts);
        }
        $parts = array_map(fn (string $part): string => preg_match('/^[a-z]+([-_][a-z]+)*$/D', $part) === 1 && strlen($part) <= 30 ? $part : ':id', $parts);

        return substr('/'.implode('/', $parts), 0, self::MAX);
    }
}
