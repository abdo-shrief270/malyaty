<?php

namespace App\Modules\Currency\Rules;

use App\Modules\Currency\Support\RateNumber;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * An exchange rate as a person types it: a decimal string above zero with at most eight decimals. A JSON number (it was
 * a float before it got here), an exponent and more decimals than are kept are refused. What passes is accepted by
 * `ExchangeRates::typed()` and `convertAt()`. Like every rule it is skipped for an empty value: add `required`.
 */
final class TypedRate implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || RateNumber::typed($value) === null) {
            $fail((string) __('multi_currency::errors.rate_invalid'));
        }
    }
}
