<?php

namespace App\Modules\Transactions\Support;

use App\Modules\Transactions\Models\Transaction;
use Illuminate\Support\Facades\Gate;

/** What the acting member may do with a transaction now: their rights, its status, and what other modules need. */
final class Abilities
{
    /**
     * @return array{update: bool, post: bool, submit: bool, void: bool, delete: bool}
     */
    public static function of(Transaction $transaction): array
    {
        $is = fn (string ...$statuses): bool => in_array($transaction->status, $statuses, true);
        $allowed = fn (string $what): bool => array_all($transaction->holds(), fn (TransactionHold $hold) => $hold->allows($what));

        $mayUpdate = ! $is(Transaction::VOID) && Gate::allows('update', $transaction);
        $mayDelete = ! $is(Transaction::VOID) && Gate::allows('delete', $transaction);
        $mayPost = $mayUpdate && $allowed(TransactionHold::POST);

        return [
            // Also when only the description and the categories can change.
            'update' => $mayUpdate && ($allowed(TransactionHold::CHANGE) || $allowed(TransactionHold::DETAILS)),
            'post' => $mayPost && $is(Transaction::DRAFT, Transaction::PENDING),
            'submit' => $mayPost && $is(Transaction::DRAFT),
            'void' => $mayDelete && $is(Transaction::PENDING, Transaction::POSTED) && $allowed(TransactionHold::VOID),
            'delete' => $mayDelete && $is(Transaction::DRAFT) && $allowed(TransactionHold::DELETE),
        ];
    }
}
