<?php

namespace App\Modules\Planning\Debts;

/** What a credit card asks for and takes. Minor units. */
final readonly class CardTerms
{
    /**
     * @param  numeric-string  $interest  percent a month
     * @param  numeric-string  $percent  the least to pay, of what is owed
     * @param  int  $least  what it asks for now. It is not paid less than that later, although the percentage of a smaller debt would be: a bank has a least amount too, and without one a
     *                      card would take longer than 50 years
     * @param  string  $from  the next day to pay on
     * @param  int  $paid  of the statement of that day already
     * @param  int  $since  what was bought after that statement: it has no interest in the first month
     */
    public function __construct(public string $interest, public string $percent, public int $least, public string $from, public int $paid = 0, public int $since = 0) {}

    /** The same card in another currency. */
    public function with(int $least, int $paid, int $since): self
    {
        return clone($this, ['least' => $least, 'paid' => $paid, 'since' => $since]);
    }
}
