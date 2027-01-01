<?php

namespace App\Modules\SharedExpenses\Support;

use App\Modules\Kernel\Http\Errors\ApiException;

/** The refusals of this module, with its messages. */
final class Refused
{
    /** `409` with a code that is also the name of the message. */
    public static function because(string $code): ApiException
    {
        return ApiException::conflict($code, __('shared_expenses::errors.'.$code));
    }

    /**
     * `422 validation_failed`.
     *
     * @param  array<string, string>  $messages  by field
     */
    public static function fields(array $messages): ApiException
    {
        return ApiException::unprocessable('validation_failed', details: ['fields' => array_map(fn (string $message) => [__('shared_expenses::errors.'.$message)], $messages)]);
    }

    /** Somebody who is to have no part any more has paid. */
    public static function hasPaid(?string $contactId): ApiException
    {
        return ApiException::conflict('due_has_payments', __('shared_expenses::errors.share_is_paid'), ['contact_id' => $contactId]);
    }
}
