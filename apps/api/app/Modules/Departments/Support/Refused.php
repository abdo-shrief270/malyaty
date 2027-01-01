<?php

namespace App\Modules\Departments\Support;

use App\Modules\Kernel\Http\Errors\ApiException;

/** The refusals of this module, with its messages. */
final class Refused
{
    /** `422 validation_failed` on a field. */
    public static function field(string $field, string $message): ApiException
    {
        return ApiException::unprocessable('validation_failed', details: ['fields' => [$field => [(string) __('departments::errors.'.$message)]]]);
    }

    /**
     * @param  array<string, int>  $details  also for the placeholders of the message
     */
    public static function conflict(string $code, array $details = []): ApiException
    {
        return ApiException::conflict($code, (string) __('departments::errors.'.$code, $details), $details);
    }
}
