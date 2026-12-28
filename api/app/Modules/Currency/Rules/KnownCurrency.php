<?php

namespace App\Modules\Currency\Rules;

use App\Modules\Currency\Support\Currencies;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** A code of the `currencies` table, in capitals. Like every rule it is skipped for an empty value: add `required`. */
final class KnownCurrency implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! app(Currencies::class)->exists($value)) {
            $fail((string) __('multi_currency::errors.currency_unknown'));
        }
    }
}
