<?php

namespace App\Modules\Transactions\Support;

use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Runs a query that adds up many joined rows, so that PostgreSQL never joins them by reading one table again for each row
 * of the other.
 *
 * With row-level security it expects far too few rows, and with old statistics (right after an import) sometimes one. The
 * plan that looks best then took more than ten minutes for 50,000 transactions. A hash join of the same rows takes a
 * fraction of a second, whatever is expected.
 */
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
        return DB::transaction(function () use ($read): mixed {
            $before = DB::scalar("select current_setting('enable_nestloop')");
            $set = fn (mixed $value) => DB::select("select set_config('enable_nestloop', ?, true)", [$value]);
            $set('off');
            $result = $read();
            // Until the end of the outermost transaction otherwise. After an error the rollback takes it back.
            $set($before);

            return $result;
        });
    }
}
