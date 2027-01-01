<?php

namespace App\Modules\Budgets\Support;

/** What an alert is about, as one member sees it now. */
final readonly class AlertReading
{
    /** A limit of a category, or of a project. */
    public const string LIMIT = 'limit';

    public const string COST_CENTER = 'cost_center';

    public const string ENVELOPE = 'envelope';

    public const string NEEDS = 'needs';

    public const string WANTS = 'wants';

    public const string SAVINGS = GroupStatus::SAVINGS;

    /**
     * @param  string  $kind  one of the constants, which are the keys of the sentences in lang/<language>/notifications.php
     * @param  string  $name  what people called it; empty for what has no name of its own
     * @param  string  $month  Y-m, the month of the plan that shows it
     * @param  array{string, string}|null  $days  the first and the last one (Y-m-d) of a budget that is one amount for all its days
     * @param  Usage|null  $usage  null when it does not hold in its month any more
     */
    public function __construct(public string $kind, public string $name, public string $month, public ?array $days, public ?Usage $usage) {}

    /** The last month it counts for. */
    public function lastMonth(): string
    {
        return $this->days === null ? $this->month : Month::of($this->days[1]);
    }
}
