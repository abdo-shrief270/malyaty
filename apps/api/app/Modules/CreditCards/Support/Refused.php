<?php

namespace App\Modules\CreditCards\Support;

use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Money\Money;

/** The refusals of this module. */
final class Refused
{
    /**
     * `422 validation_failed` on a field, with a message of this module or, with its own key, of another.
     *
     * @param  array<string, int|string>  $replace
     */
    public static function field(string $field, string $message, array $replace = []): ApiException
    {
        return ApiException::unprocessable('validation_failed', details: ['fields' => [$field => [(string) __(str_contains($message, '::') ? $message : 'credit_cards::errors.'.$message, $replace)]]]);
    }

    /**
     * Every amount of a card is in the currency of its account.
     *
     * @param  array<string, Money|null>  $amounts  by field
     */
    public static function unlessIn(string $currency, array $amounts): void
    {
        foreach ($amounts as $field => $amount) {
            if ($amount !== null && $amount->currency !== $currency) {
                throw self::field($field, 'amount_of_other_currency', ['currency' => $currency]);
            }
        }
    }

    public static function suggestionGone(): ApiException
    {
        return ApiException::conflict('suggestion_gone', (string) __('credit_cards::errors.suggestion_gone'));
    }
}
