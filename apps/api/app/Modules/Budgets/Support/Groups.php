<?php

namespace App\Modules\Budgets\Support;

use BcMath\Number;

/** Needs, wants and savings of a month, as GroupStatus counts them. */
final readonly class Groups
{
    /**
     * @param  array<string, int>  $targets  percents of the income, by group
     * @param  array<string, Usage>  $usages  by group
     * @param  array<string, array<string, Number>>  $spending  by group and category, '' for no group and for no category
     * @param  Number|null  $setAside  what was put aside without spending it, which is in the usage of `savings` too; null when the member may not know
     * @param  list<string>  $unconverted  currencies in which something was put aside that has no rate
     */
    public function __construct(
        public Number $income,
        public array $targets,
        public array $usages,
        public array $spending,
        public ?Number $setAside,
        public array $unconverted,
    ) {}

    /** The income, and everything that was spent of it or put aside, as far as the member may know. */
    public function total(): Usage
    {
        return new Usage($this->income, new Number(0), ($this->setAside ?? new Number(0)) + Usage::sum(array_map(Usage::sum(...), $this->spending)));
    }
}
