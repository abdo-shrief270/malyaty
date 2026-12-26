<?php

namespace App\Modules\Transactions\Support;

use App\Modules\Transactions\Models\Transaction;

/**
 * Something that has to happen before a transaction is posted, such as an approval (docs/01-architecture.md §12). A module
 * registers its rule in PostingRules. Both methods run inside the transaction that writes the row, with the workspace bound,
 * and for each side of a transfer on its own: when one side is held back, both are.
 */
interface PostingRule
{
    /**
     * Asked when a transaction is about to be posted, new or not. It is not stored yet as it is here; its `lines` are
     * loaded. Ask your own tables whether this one has what it needs by now.
     */
    public function holdsBack(Transaction $transaction): bool;

    /** The transaction this rule held back is stored now, as `pending`. Make the row that lets it through later. */
    public function heldBack(Transaction $transaction): void;
}
