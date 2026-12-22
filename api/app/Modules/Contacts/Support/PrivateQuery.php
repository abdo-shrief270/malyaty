<?php

namespace App\Modules\Contacts\Support;

use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use RuntimeException;

/**
 * Runs a query that has names, phone numbers, emails or notes in it. The message of a failed query repeats its values,
 * and PostgreSQL's own words can repeat the whole row; that message goes to the error log, where contacts do not belong
 * (they never agreed to be here). What is thrown instead says only which kind of error it was.
 */
final class PrivateQuery
{
    /**
     * @template T
     *
     * @param  Closure(): T  $query
     * @return T
     *
     * @throws UniqueConstraintViolationException for the caller, who must not let it out
     */
    public static function run(Closure $query): mixed
    {
        try {
            return $query();
        } catch (UniqueConstraintViolationException $e) {
            throw $e;
        } catch (QueryException $e) {
            // Not as the previous one: the log writes that one out too.
            throw new RuntimeException('A query on contacts or dues failed with SQLSTATE '.$e->getCode().'.');
        }
    }
}
