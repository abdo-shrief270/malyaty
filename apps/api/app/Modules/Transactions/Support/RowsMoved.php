<?php

namespace App\Modules\Transactions\Support;

use Closure;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * What was read to find out which locks are needed had changed when they were held. The locks of the attempt are given
 * back by its savepoint, and the next one reads again.
 *
 * @internal
 */
final class RowsMoved extends RuntimeException
{
    private const int ATTEMPTS = 4;

    /**
     * @template T
     *
     * @param  Closure(): T  $attempt
     * @return T
     */
    public static function retry(Closure $attempt): mixed
    {
        for ($left = self::ATTEMPTS; ; $left--) {
            try {
                return DB::transaction($attempt);
            } catch (RowsMoved $e) {
                if ($left <= 1) {
                    throw $e;
                }
            }
        }
    }
}
