<?php

namespace App\Modules\Holdings\Support;

use App\Modules\Kernel\Money\Money;
use App\Modules\Reports\Support\Sums;

/** What one member owns and owes on a day, in the currency of the workspace. Made by NetWorth. */
final readonly class Position
{
    /**
     * @param  list<OwnedLine>  $owns
     * @param  list<OwedLine>  $owes
     * @param  list<string>  $missing  currencies without a rate that day
     * @param  array<string, string>  $withoutPrice  gold without a price that day: its name by its id
     */
    public function __construct(public string $day, public array $owns, public array $owes, public array $missing, public array $withoutPrice, private Sums $sums) {}

    public function assets(): Money
    {
        return $this->sum(array_column($this->owns, 'amount'));
    }

    public function liabilities(): Money
    {
        return $this->sum(array_column($this->owes, 'amount'));
    }

    public function net(): Money
    {
        return $this->assets()->minus($this->liabilities());
    }

    /** Everything that was there is in it. */
    public function isWhole(): bool
    {
        return $this->missing === [] && $this->withoutPrice === [];
    }

    /**
     * @return array{on: string, net: Money, assets: Money, liabilities: Money}
     */
    public function point(): array
    {
        return ['on' => $this->day, 'net' => $this->net(), 'assets' => $this->assets(), 'liabilities' => $this->liabilities()];
    }

    /**
     * @param  array<Money>  $amounts
     */
    private function sum(array $amounts): Money
    {
        return $this->sums->money(Sums::add(array_map(fn (Money $amount): string => (string) $amount->amount, $amounts)));
    }
}
