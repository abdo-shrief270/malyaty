<?php

namespace App\Modules\Forecast\Support;

use App\Modules\Kernel\Money\Money;

/** What a member has now and what is expected to move until a day. Made by Support\Ahead. */
final readonly class Outlook
{
    /**
     * @param  int  $inAccounts  in the base currency
     * @param  list<Movement>  $movements  valued, in the order of the days they count on
     * @param  list<string>  $accountIds  the accounts that count
     * @param  list<string>  $missingCurrencies
     */
    public function __construct(
        public string $today,
        public string $until,
        public string $currency,
        public int $inAccounts,
        public array $movements,
        public array $accountIds,
        public array $missingCurrencies,
    ) {}

    public function money(int $amount): Money
    {
        return Money::of($amount, $this->currency);
    }

    /**
     * What a list may show: all that really moves.
     *
     * @return list<Movement>
     */
    public function coming(): array
    {
        return array_values(array_filter($this->movements, fn (Movement $movement) => ! $movement->isSetAside));
    }

    /** @return list<Movement> */
    public function counted(): array
    {
        return array_values(array_filter($this->movements, fn (Movement $movement) => $movement->counts));
    }
}
