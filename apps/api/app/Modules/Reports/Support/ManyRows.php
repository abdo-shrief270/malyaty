<?php

namespace App\Modules\Reports\Support;

use App\Modules\Transactions\Support\ManyRows as Rows;
use Closure;

/** For a query that adds up many joined rows: see Transactions\Support\ManyRows, which is this for the modules that use Reports. */
final class ManyRows
{
    /**
     * @template T
     *
     * @param  Closure(): T  $read
     * @return T
     */
    public static function read(Closure $read): mixed
    {
        return Rows::read($read);
    }
}
