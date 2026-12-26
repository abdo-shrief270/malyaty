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
    /**
     * @param  array<string, mixed>  $data
     */
    public static function make(array $data, ?string $userId): Transaction
    {
        $status = $data['status'] ?? Transaction::POSTED;
        if (! in_array($status, [Transaction::DRAFT, Transaction::PENDING, Transaction::POSTED], true)) {
            throw new InvalidArgumentException('A new transaction is a draft, pending or posted.');
        }

        return new Transaction([
            ...Arr::only($data, ['source', 'source_ref', 'scheduled_occurrence_id', 'expense_claim_id', 'meta']),
            'status' => $status,
            'created_by' => $userId,
        ]);
    }
}
