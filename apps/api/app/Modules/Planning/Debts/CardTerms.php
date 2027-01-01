<?php

namespace App\Modules\Planning\Debts;

/** What a credit card asks for and takes. Minor units. */
final readonly class CardTerms
{
    /**
     * @param  numeric-string  $interest  percent a month
     * @param  numeric-string  $percent  the least to pay, of what is owed
     * @param  int  $minimum  the least of the statement that is to be paid on `from`, or of what will be on it
     * @param  int  $least  that of all that is owed now. After that statement it is not paid less than this, although the percentage of a smaller debt would be: a bank has a least amount
     *                      too, and without one a card would take longer than 50 years
     * @param  string  $from  the next day to pay on
     * @param  int  $paid  of the statement of that day already
     * @param  int  $since  what was bought after that statement: it has no interest in the first month
     * @param  bool  $isCharged  whether what is owed has the interest of this month already
     */
    public function __construct(
        public string $interest,
        public string $percent,
        public int $minimum,
        public int $least,
        public string $from,
        public int $paid = 0,
        public int $since = 0,
        public bool $isCharged = false,
    ) {}

    /** The same card in another currency. */
    public function with(int $minimum, int $least, int $paid, int $since): self
    {
        return clone($this, ['minimum' => $minimum, 'least' => $least, 'paid' => $paid, 'since' => $since]);
    }
}
