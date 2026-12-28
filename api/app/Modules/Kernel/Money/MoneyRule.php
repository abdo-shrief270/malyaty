<?php

namespace App\Modules\Kernel\Money;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Validates the API money shape `{ amount, currency }`: an integer amount in minor units (a float or a numeric
 * string fails) and a three-letter currency code.
 */
final class MoneyRule implements ValidationRule
{
    public function __construct(private readonly bool $allowNegative = false, private readonly bool $allowZero = true) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $valid = is_array($value)
            && is_int($value['amount'] ?? null)
            && is_string($value['currency'] ?? null)
            && preg_match('/^[A-Z]{3}$/', $value['currency']) === 1
            && ($this->allowNegative || $value['amount'] >= 0)
            && ($this->allowZero || $value['amount'] !== 0);

        if (! $valid) {
            $fail('kernel::validation.money')->translate();
        }
    }
}
