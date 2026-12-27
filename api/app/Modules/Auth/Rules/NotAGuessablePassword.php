<?php

namespace App\Modules\Auth\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Refuses the passwords that are tried first: the best known ones, one character or a run of neighbours ("12345678",
 * "abcdefgh", "qwertyuiop"), and any of them with a few digits or signs at the end. Nothing is asked of a service
 * outside.
 */
final class NotAGuessablePassword implements ValidationRule
{
    private const array WORDS = [
        'password', 'passw0rd', 'p@ssword', 'p@ssw0rd', 'pass', 'admin', 'administrator', 'welcome', 'letmein', 'iloveyou', 'sunshine',
        'princess', 'football', 'baseball', 'superman', 'batman', 'dragon', 'monkey', 'master', 'shadow', 'michael', 'computer', 'internet',
        'samsung', 'google', 'facebook', 'whatever', 'trustno1', 'changeme', 'secret', 'test', 'user', 'login', 'hello', 'freedom', 'charlie',
        'liverpool', 'barcelona', 'realmadrid', 'chelsea', 'pokemon', 'starwars', 'zaq12wsx', '1q2w3e4r', '1q2w3e4r5t', '1qaz2wsx', 'q1w2e3r4',
        'mohamed', 'mohammed', 'muhammad', 'ahmed', 'mahmoud', 'mostafa', 'abdallah', 'abdullah', 'allah', 'allahakbar', 'bismillah', 'habibi',
        'egypt', 'cairo', 'zamalek', 'alahly', 'ahly', 'masr',
    ];

    private const array ROWS = ['0123456789012345678901234567890', 'abcdefghijklmnopqrstuvwxyz', 'qwertyuiopasdfghjklzxcvbnm', 'qazwsxedcrfvtgbyhnujmikolp'];

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && self::isGuessable(mb_strtolower($value))) {
            $fail('auth::errors.password_guessable')->translate();
        }
    }

    private static function isGuessable(string $password): bool
    {
        // One or two characters over and over: "aaaaaaaa", "12121212".
        if (preg_match('/^(.{1,4})\1+$/us', $password) === 1) {
            return true;
        }

        $start = (string) preg_replace('/[\d\W_]{1,6}$/u', '', $password);

        foreach (self::ROWS as $row) {
            foreach ([$row, strrev($row)] as $run) {
                if (str_contains($run, $password) || (strlen($start) >= 3 && str_contains($run, $start))) {
                    return true;
                }
            }
        }

        return in_array($password, self::WORDS, true) || in_array($start, self::WORDS, true);
    }
}
