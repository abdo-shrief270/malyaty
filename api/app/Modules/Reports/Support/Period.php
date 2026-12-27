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

    /** The period right before: as many whole months when this one is made of whole months, else as many days. */
    public function previous(): self
    {
        [$from, $to] = [self::day($this->from), self::day($this->to)];
        $before = $from->subDay()->toDateString();
        if ($from->day === 1 && $to->isLastOfMonth()) {
            $months = ($to->year - $from->year) * 12 + $to->month - $from->month + 1;

            return new self($from->subMonthsNoOverflow($months)->toDateString(), $before);
        }

        return new self($from->subDays((int) $from->diffInDays($to) + 1)->toDateString(), $before);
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
