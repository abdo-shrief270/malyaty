<?php

namespace App\Modules\Transactions\Support;

use App\Modules\Transactions\Models\Transaction;
use Illuminate\Support\Arr;
use InvalidArgumentException;

/**
 * What a new transaction has whatever its type: a status, where it comes from and who recorded it.
 *
 * @internal
 */
final class NewTransaction
{
    /** What a module notes on its own transactions, when it makes them and later. Not for clients. */
    public const array OF_MODULES = ['scheduled_occurrence_id', 'expense_claim_id', 'meta'];

    /** Of the column. */
    private const int MAX_SOURCE_REF = 255;

    /**
     * @param  array<string, mixed>  $data
     */
    public static function make(array $data, ?string $userId): Transaction
    {
        $status = $data['status'] ?? Transaction::POSTED;
        if (! in_array($status, [Transaction::DRAFT, Transaction::PENDING, Transaction::POSTED], true)) {
            throw new InvalidArgumentException('A new transaction is a draft, pending or posted.');
        }
        if (mb_strlen($data['source_ref'] ?? '') > self::MAX_SOURCE_REF) {
            // Cut, nobody would find it again.
            throw new InvalidArgumentException('A `source_ref` has at most '.self::MAX_SOURCE_REF.' characters.');
        }

        return new Transaction([
            ...Arr::only($data, ['source', 'source_ref', ...self::OF_MODULES]),
            'status' => $status,
            'created_by' => $userId,
        ]);
    }
}
