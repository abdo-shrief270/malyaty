<?php

namespace App\Modules\Budgets\Support;

use BcMath\Number;

/** The envelopes at the end of a month, as EnvelopeStatus counts them. */
final readonly class Envelopes
{
    /**
     * @param  array<string, Usage>  $usages  by category
     * @param  array<string, bool>  $rollovers  by category
     * @param  Number  $fromBefore  what was not allotted, and what came back
     * @param  array<string, Number>  $without  what was spent without an envelope, by category, '' for none
     * @param  MonthlySpending  $read  from the first month of the mode on
     */
    public function __construct(
        public array $usages,
        public array $rollovers,
        public Number $fromBefore,
        public array $without,
        public MonthlySpending $read,
        public string $month,
    ) {}

    public function allotted(): Number
    {
        return Usage::total($this->usages)->amount;
    }

    public function toAllot(): Number
    {
        return $this->read->income($this->month) + $this->fromBefore - $this->allotted();
    }

    public function spentWithout(): Number
    {
        return Usage::sum($this->without);
    }

    /** What goes back at the end of the month to what can be allotted: with the spending without an envelope, so it can be below zero. */
    public function comesBack(): Number
    {
        $left = -1 * $this->spentWithout();
        foreach ($this->usages as $id => $usage) {
            if (! $this->rollovers[$id]) {
                $left += $usage->left();
            }
        }

        return $left;
    }

    /** The envelope that pays for a category: its own, or else that of its parent. */
    public static function payer(string $categoryId, ?string $parentId, callable $has): ?string
    {
        return match (true) {
            $has($categoryId) => $categoryId,
            $parentId !== null && $has($parentId) => $parentId,
            default => null,
        };
    }
}
