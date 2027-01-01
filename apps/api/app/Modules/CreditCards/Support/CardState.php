<?php

namespace App\Modules\CreditCards\Support;

use App\Modules\Accounts\Models\Account;
use App\Modules\CreditCards\Models\CreditCard;
use App\Modules\Kernel\Money\Money;

/** One card as it is now: what a screen shows, and what a calendar or a forecast needs. Made by Support\Cards. */
final readonly class CardState
{
    /**
     * @param  CreditCard|null  $settings  null until somebody sets them: then only `used` and `kept` are known
     * @param  list<StatementState>  $statements  the last one and every one that is not paid, the first day first
     * @param  int  $kept  minor units of instalments that are still to come
     * @param  string  $openFrom  the first day after the last statement
     */
    public function __construct(
        public Account $account,
        public ?CreditCard $settings,
        private array $statements,
        private CardLedger $ledger,
        private int $kept,
        public string $openFrom,
        public string $closesOn,
    ) {}

    public function used(): Money
    {
        return $this->money(max($this->owed(), 0));
    }

    /** What is owed now, in minor units. Below zero when more was paid than that. */
    public function owed(): int
    {
        return $this->ledger->owed();
    }

    /** The bank keeps the whole of a purchase from the limit, also when its payments come month by month. */
    public function kept(): Money
    {
        return $this->money($this->kept);
    }

    /** More than the limit when more was paid than the card owed. */
    public function available(): ?Money
    {
        return $this->settings === null ? null : $this->settings->limit->minus($this->money($this->owed()))->minus($this->kept());
    }

    /** The last statement while something of it is left. What was left over from the ones before is in it. */
    public function toPay(): ?StatementState
    {
        $last = array_last($this->statements);

        return $last === null || $last->left === 0 ? null : $last;
    }

    /** What is left of statements whose day to pay has passed without the least that was to pay. A part of toPay(). */
    public function overdue(): ?Money
    {
        $last = array_last(array_filter($this->statements, fn (StatementState $one): bool => $one->status() === StatementState::OVERDUE));

        return $last === null ? null : $this->money($last->left);
    }

    /** Everything that went off the card since the last statement. */
    public function spent(): Money
    {
        return $this->money($this->ledger->wentOut(CardDays::plus($this->openFrom, -1)));
    }

    public function money(int $amount): Money
    {
        return Money::of($amount, $this->account->currency);
    }
}
