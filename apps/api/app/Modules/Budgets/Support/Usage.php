<?php

namespace App\Modules\Budgets\Support;

use App\Modules\Kernel\Money\Money;
use App\Modules\Reports\Support\Sums;
use BcMath\Number;

/** What there is to spend in one budget, envelope or group, and what is spent of it, in minor units of the base currency. */
final readonly class Usage
{
    /**
     * @param  list<int>  $thresholds  in percent
     */
    public function __construct(public Number $amount, public Number $carried, public Number $spent, private array $thresholds = []) {}

    /**
     * @param  iterable<self>  $usages
     */
    public static function total(iterable $usages): self
    {
        $amount = $carried = $spent = new Number(0);
        foreach ($usages as $usage) {
            $amount += $usage->amount;
            $carried += $usage->carried;
            $spent += $usage->spent;
        }

        return new self($amount, $carried, $spent);
    }

    /**
     * @param  iterable<Number>  $amounts
     */
    public static function sum(iterable $amounts): Number
    {
        $sum = new Number(0);
        foreach ($amounts as $amount) {
            $sum += $amount;
        }

        return $sum;
    }

    public function left(): Number
    {
        return $this->amount + $this->carried - $this->spent;
    }

    /** In whole percents, rounded down. Null when there is nothing it could be a part of. */
    public function percent(): ?int
    {
        $there = $this->amount + $this->carried;

        return $there > 0 ? (int) bcdiv((string) ($this->spent * 100), (string) $there, 0) : null;
    }

    /**
     * The thresholds that are reached. Any spending passes all of them when there is nothing to spend, and nothing spent passes none.
     *
     * @return list<int>
     */
    public function passed(): array
    {
        $there = max($this->amount + $this->carried, new Number(0));

        return array_values(array_filter($this->thresholds, fn (int $threshold): bool => $this->spent > 0 && $this->spent * 100 >= $there * $threshold));
    }

    /**
     * @return array{amount: Money, carried_over: Money, spent: Money, left: Money, percent: int|null}
     */
    public function toArray(Sums $sums): array
    {
        return [
            'amount' => $sums->money((string) $this->amount),
            'carried_over' => $sums->money((string) $this->carried),
            'spent' => $sums->money((string) $this->spent),
            'left' => $sums->money((string) $this->left()),
            'percent' => $this->percent(),
        ];
    }
}
