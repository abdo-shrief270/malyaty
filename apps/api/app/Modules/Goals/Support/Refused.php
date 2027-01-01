<?php

namespace App\Modules\Goals\Support;

use App\Modules\Kernel\Http\Errors\ApiException;

/** The refusals of this module. */
final class Refused
{
    /** `422 validation_failed` on a field, with a message of this module or, with its own key, of another. */
    public static function field(string $field, string $message): ApiException
    {
        return ApiException::unprocessable('validation_failed', details: ['fields' => [$field => [(string) __(str_contains($message, '::') ? $message : 'goals::errors.'.$message)]]]);
    }

    public static function conflict(string $code): ApiException
    {
        return ApiException::conflict($code, (string) __('goals::errors.'.$code));
    }
}
