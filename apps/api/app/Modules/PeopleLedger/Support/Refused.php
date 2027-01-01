<?php

namespace App\Modules\PeopleLedger\Support;

use App\Modules\Kernel\Http\Errors\ApiException;

/** `409` with a code and a message of this module. */
final class Refused
{
    public static function because(string $code): ApiException
    {
        return ApiException::conflict($code, __('people_ledger::errors.'.$code));
    }
}
