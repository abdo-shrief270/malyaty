<?php

namespace App\Modules\Transactions\Support;

use App\Modules\Contacts\Support\SearchText;
use App\Modules\Kernel\Money\Money;
use App\Modules\Transactions\Models\Transaction;

/**
 * What two records of one payment have in common (docs/01-architecture.md §14): account, day, amount and normalised
 * description. Every transaction has it in `fingerprint`; whoever brings transactions in from outside calculates it for a
 * candidate and looks for the same one:
 *
 *     Transaction::query()->where('fingerprint', Fingerprint::of($accountId, $day, Money::of(-4500, 'EGP'), $text))
 *
 * The same one is a hint and no proof: two coffees on one day are two coffees. A void transaction has one too.
 */
final class Fingerprint
{
    /**
     * @param  string  $day  Y-m-d
     * @param  Money  $change  what it does to the balance: negative when the money goes out
     */
    public static function of(string $accountId, string $day, Money $change, ?string $description): string
    {
        return hash('sha256', implode('|', [strtolower($accountId), $day, $change->amount, $change->currency, SearchText::key((string) $description)]));
    }

    public static function ofTransaction(Transaction $transaction): string
    {
        return self::of($transaction->account_id, $transaction->occurred_on, $transaction->signedAmount(), $transaction->description);
    }
}
