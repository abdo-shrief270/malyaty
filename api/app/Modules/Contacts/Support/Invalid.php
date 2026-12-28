<?php

namespace App\Modules\Contacts\Support;

use App\Modules\Kernel\Http\Errors\ApiException;

/** `422 validation_failed` on a field, with a message of this module. */
final class Invalid
{
    /**
     * @param  array<string, int|string>  $replace
     */
    public static function field(string $field, string $message, array $replace = []): ApiException
    {
        return ApiException::unprocessable('validation_failed', details: ['fields' => [$field => [__('contacts::errors.'.$message, $replace)]]]);
    }
}
