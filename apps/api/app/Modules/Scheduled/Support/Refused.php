<?php

namespace App\Modules\Scheduled\Support;

use App\Modules\Kernel\Http\Errors\ApiException;

/** The refusals of this module. */
final class Refused
{
    /**
     * `422 validation_failed` on a field.
     *
     * @param  array<string, int|string>  $replace
     */
    public static function field(string $field, string $message, array $replace = []): ApiException
    {
        return ApiException::unprocessable('validation_failed', details: ['fields' => [$field => [__('scheduled::errors.'.$message, $replace)]]]);
    }

    public static function conflict(string $code): ApiException
    {
        return ApiException::conflict($code, __('scheduled::errors.'.$code));
    }

    /** Somebody recorded, skipped or changed it at this very moment. Everything is rolled back. */
    public static function changed(): ApiException
    {
        return self::conflict('occurrence_changed');
    }

    /** The transaction that waits for it was moved to an account the member does not see. */
    public static function transactionHidden(): ApiException
    {
        return ApiException::forbidden('forbidden', __('scheduled::errors.transaction_hidden'));
    }
}
