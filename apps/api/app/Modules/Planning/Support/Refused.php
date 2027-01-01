<?php

namespace App\Modules\Planning\Support;

use App\Modules\Kernel\Http\Errors\ApiException;

/** The refusals of this module. */
final class Refused
{
    /** `422 validation_failed` on a field. */
    public static function field(string $field, string $message): ApiException
    {
        return ApiException::unprocessable('validation_failed', details: ['fields' => [$field => [__('planning::errors.'.$message)]]]);
    }

    public static function conflict(string $code): ApiException
    {
        return ApiException::conflict($code, __('planning::errors.'.$code));
    }
}
