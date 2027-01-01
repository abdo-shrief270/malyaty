<?php

namespace App\Modules\CreditCards\Support;

use App\Modules\CreditCards\Models\CardStatement;

/** What a statement came to and how far it is paid, from the transactions. See README.md for why it adds up. Minor units. */
final readonly class StatementState
{
    public const string OPEN = 'open';

    public const string PARTIAL = 'partial';

    public const string PAID = 'paid';

    public const string OVERDUE = 'overdue';

    /** What was owed at the end of the statement day, all that was left over before included. Below zero when more was paid than that. */
    public int $balance;

    /** The least to pay, rounded up. */
    public int $minimum;

    /** What came in since, up to the balance. */
    public int $paid;

    public int $left;

    /** Whether it is the remembered balance. */
    public bool $isSettled;

    /**
     * @param  CardLedger  $ledger  that knows the days after the statement day
     */
    public function __construct(public CardStatement $statement, private CardLedger $ledger, private string $today)
    {
        $cameIn = $ledger->cameIn($statement->period_end_on);
        $settled = $statement->settled_balance_amount;
        // Once paid it stays what it was, for as long as that money is there, and the one that had paid the statements before it: its balance has
        // nothing of them, so what they lack now would be hidden.
        $this->isSettled = $settled !== null && $cameIn >= $settled && $ledger->cameInUpTo($statement->period_end_on) >= (int) $statement->settled_came_in_amount;
        $this->balance = $this->isSettled ? (int) $settled : $ledger->owedOn($statement->period_end_on);
        $owed = max($this->balance, 0);
        $this->paid = min($owed, $cameIn);
        $this->left = $owed - $this->paid;
        $this->minimum = self::least($owed, $statement->min_payment_percent);
    }

    /**
     * @param  numeric-string  $percent
     */
    public static function least(int $owed, string $percent): int
    {
        return (int) bcadd(bcdiv(bcadd(bcmul((string) $owed, $percent, 2), '99.99', 2), '100', 4), '0', 0);
    }

    public function status(): string
    {
        return match (true) {
            $this->left === 0 => self::PAID,
            $this->statement->due_on < $this->today && $this->paid < $this->minimum => self::OVERDUE,
            $this->paid > 0 => self::PARTIAL,
            default => self::OPEN,
        };
    }

    /** What goes with a balance that is remembered now. One that is already keeps what it has. */
    public function cameInBefore(): int
    {
        return $this->isSettled ? (int) $this->statement->settled_came_in_amount : $this->ledger->cameInUpTo($this->statement->period_end_on);
    }

    /** The day of the payment that paid the last of it. */
    public function paidOn(): ?string
    {
        return $this->left > 0 || $this->balance <= 0 ? null : $this->ledger->dayWhenIn($this->balance, $this->statement->period_end_on);
    }

    /**
     * Whether its balance is remembered from now on: it was paid, or it was nothing and its day to pay is over. Not on the statement day, which still counts.
     */
    public function isOver(): bool
    {
        return $this->left === 0 && $this->today > ($this->balance > 0 ? $this->statement->period_end_on : $this->statement->due_on);
    }
}
