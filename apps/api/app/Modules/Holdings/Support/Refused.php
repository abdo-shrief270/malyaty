<?php

namespace App\Modules\Holdings\Support;

use App\Modules\Kernel\Http\Errors\ApiException;

/** The refusals of this module. */
final class Refused
{
    /**
     * `422 validation_failed` on a field, with a message of this module.
     *
     * @param  array<string, int|string>  $replace
     */
    public static function field(string $field, string $message, array $replace = []): ApiException
    {
        return ApiException::unprocessable('validation_failed', details: ['fields' => [$field => [(string) __('holdings::errors.'.$message, $replace)]]]);
    }

    public static function conflict(string $code): ApiException
    {
        return ApiException::conflict($code, (string) __('holdings::errors.'.$code));
    }
}
