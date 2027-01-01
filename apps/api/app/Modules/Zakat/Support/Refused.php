<?php

namespace App\Modules\Zakat\Support;

use App\Modules\Kernel\Http\Errors\ApiException;

/** The refusals of this module. */
final class Refused
{
    /**
     * `422 validation_failed` on fields, each with a message of this module.
     *
     * @param  array<string, string>  $messages  by field
     * @param  array<string, string>  $replace
     */
    public static function fields(array $messages, array $replace = []): ApiException
    {
        return ApiException::unprocessable('validation_failed', details: ['fields' => array_map(fn (string $message): array => [(string) __('zakat::errors.'.$message, $replace)], $messages)]);
    }

    public static function conflict(string $code): ApiException
    {
        return ApiException::conflict($code, (string) __('zakat::errors.'.$code));
    }
}
