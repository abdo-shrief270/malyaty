<?php

namespace App\Modules\Entitlements\Support;

use App\Modules\Kernel\Tenancy\Workspace;
use Closure;
use Illuminate\Support\Carbon;

/**
 * How each plan metric is counted (docs/04-modules-and-onboarding.md §7).
 *
 *   month  resets on the first day of the month     ai_credits, webhook_events
 *   day    resets every day                         api_requests
 *   total  a running total that goes up and down    storage_bytes
 *   count  counted from the rows themselves         members
 *
 * Periods follow the workspace's timezone, as business dates do. A metric this class does not know is monthly.
 */
final class Metrics
{
    public const string MONTH = 'month';

    public const string DAY = 'day';

    public const string TOTAL = 'total';

    public const string COUNT = 'count';

    private const array KINDS = [
        'ai_credits' => self::MONTH,
        'webhook_events' => self::MONTH,
        'api_requests' => self::DAY,
        'storage_bytes' => self::TOTAL,
        'members' => self::COUNT,
    ];

    /** The metrics whose limit something really checks. Add one here with the first call of Quota for it. */
    public const array CHECKED = ['ai_credits', 'storage_bytes', 'members'];

    /** @var array<string, Closure(): int> */
    private array $counters = [];

    /**
     * Metrics in the order they are shown: the ones this class knows first, then the rest by name.
     *
     * @param  list<string>  $metrics
     * @return list<string>
     */
    public function sorted(array $metrics): array
    {
        $known = array_values(array_intersect(array_keys(self::KINDS), $metrics));
        $others = array_values(array_diff($metrics, $known));
        sort($others);

        return [...$known, ...$others];
    }

    public function kind(string $metric): string
    {
        return self::KINDS[$metric] ?? self::MONTH;
    }

    /**
     * How a `count` metric is counted in the bound workspace.
     *
     * @param  Closure(): int  $counter
     */
    public function countUsing(string $metric, Closure $counter): void
    {
        $this->counters[$metric] = $counter;
    }

    public function count(string $metric): int
    {
        return isset($this->counters[$metric]) ? ($this->counters[$metric])() : 0;
    }

    /** The key of the running period in `usage_counters.period`. Null for a `count` metric, which has no counter. */
    public function period(string $metric, Workspace $workspace): ?string
    {
        return $this->periodIn($metric, $workspace->workspaceTimezone());
    }

    /** The same for every workspace of a timezone. */
    public function periodIn(string $metric, string $timezone): ?string
    {
        $now = Carbon::now($timezone);

        return match ($this->kind($metric)) {
            self::MONTH => $now->format('Y-m'),
            self::DAY => $now->format('Y-m-d'),
            self::TOTAL => 'total',
            default => null,
        };
    }

    /** The date the usage starts again from zero, or null when it never does. */
    public function resetsOn(string $metric, Workspace $workspace): ?string
    {
        $now = Carbon::now($workspace->workspaceTimezone());

        return match ($this->kind($metric)) {
            self::MONTH => $now->startOfMonth()->addMonth()->toDateString(),
            self::DAY => $now->addDay()->toDateString(),
            default => null,
        };
    }
}
