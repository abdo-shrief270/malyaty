<?php

namespace App\Modules\CostCenters\Support;

use App\Modules\CostCenters\Models\AssetReminder;
use App\Modules\Kernel\Http\Errors\ApiException;

/** The refusals of this module, with its messages. */
final class Refused
{
    /**
     * `422 validation_failed` on a field.
     *
     * @param  array<string, string|int>  $replace
     * @param  array<string, mixed>  $details
     */
    public static function field(string $field, string $message, array $replace = [], array $details = []): ApiException
    {
        return ApiException::unprocessable('validation_failed', details: ['fields' => [$field => [(string) __('cost_centers::errors.'.$message, $replace)]], ...$details]);
    }

    public static function conflict(string $code): ApiException
    {
        return ApiException::conflict($code, (string) __('cost_centers::errors.'.$code, ['most' => AssetReminder::MAX_PER_COST_CENTER]));
    }
}
