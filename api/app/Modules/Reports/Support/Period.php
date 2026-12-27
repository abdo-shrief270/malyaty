<?php

namespace App\Modules\Reports\Support;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/** The days a report is about, both ends included: plain dates (Y-m-d) in the timezone of the workspace. */
final readonly class Period
{
    public const int MAX_YEARS = 5;

    public function __construct(public string $from, public string $to)
    {
        // Both are read here, so a day that is none never reaches the database.
        if (self::day($from) > self::day($to)) {
            throw new InvalidArgumentException("A period cannot end on {$to} before it starts on {$from}.");
        }
    }

    /** The whole calendar month a day is in. */
    public static function month(string $day): self
    {
        $day = self::day($day);

        return new self($day->startOfMonth()->toDateString(), $day->endOfMonth()->toDateString());
    }

    /** That month until the day itself. */
    public static function monthTo(string $day): self
    {
        return new self(self::day($day)->startOfMonth()->toDateString(), $day);
    }

    /** The last day a period can have that starts on this one. */
    public static function lastDayFrom(string $from): string
    {
        return self::day($from)->addYearsNoOverflow(self::MAX_YEARS)->subDay()->toDateString();
    }

    /** Whether this is a day as the constructor takes it. The 30th of February is none. */
    public static function isDay(string $day): bool
    {
        try {
            self::day($day);

            return true;
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    public function dayBefore(): string
    {
        return self::day($this->from)->subDay()->toDateString();
    }

    /**
     * What this period is compared with:
     *
     * - whole months that are over, or have not begun: as many whole months right before
     * - from the 1st within one month, or not over yet: the same days, as many months earlier as it takes to be before it,
     *   and only until today. A day that month does not have becomes its last one
     * - all others: as many days right before
     *
     * @param  string  $today  in the timezone of the workspace
     */
    public function previous(string $today): self
    {
        [$from, $to] = [self::day($this->from), self::day($this->to)];
        $isRunning = $this->from <= $today && $today < $this->to;
        $months = ($to->year - $from->year) * 12 + $to->month - $from->month + ($to->day >= $from->day ? 1 : 0);
        if ($from->day === 1 && $to->isLastOfMonth() && ! $isRunning) {
            return new self($from->subMonthsNoOverflow($months)->toDateString(), $this->dayBefore());
        }
        if ($this->to > $today || ($from->day === 1 && $to->isSameMonth($from))) {
            $until = $isRunning ? self::day($today) : $to;

            return new self($from->subMonthsNoOverflow($months)->toDateString(), $until->subMonthsNoOverflow($months)->toDateString());
        }

        return new self($from->subDays((int) $from->diffInDays($to) + 1)->toDateString(), $this->dayBefore());
    }

    /** The same days one month earlier. A day that month does not have becomes its last one. */
    public function monthBefore(): self
    {
        return new self(self::day($this->from)->subMonthNoOverflow()->toDateString(), self::day($this->to)->subMonthNoOverflow()->toDateString());
    }

    /**
     * Every month or week the period touches, in order.
     *
     * @return non-empty-list<Bucket>
     */
    public function buckets(Interval $interval): array
    {
        $buckets = [];
        $start = $interval->startOf(self::day($this->from));
        do {
            $next = $interval->after($start);
            [$key, $last] = [$start->toDateString(), $next->subDay()->toDateString()];
            [$from, $to] = [max($key, $this->from), min($last, $this->to)];
            $buckets[] = new Bucket($key, $from, $to, $from !== $key || $to !== $last);
            $start = $next;
        } while ($start->toDateString() <= $this->to);

        return $buckets;
    }

    /**
     * @return array{from: string, to: string}
     */
    public function toArray(): array
    {
        return ['from' => $this->from, 'to' => $this->to];
    }

    private static function day(string $day): CarbonImmutable
    {
        $date = CarbonImmutable::createFromFormat('!Y-m-d', $day, 'UTC');

        return $date !== null && $date->toDateString() === $day ? $date : throw new InvalidArgumentException("[{$day}] is not a date.");
    }
}
