<?php

namespace App\Modules\Scheduled\Support;

use Carbon\CarbonImmutable;

/**
 * The days on which something repeats. It counts from the first day each time, so what starts on the 31st falls on the last day
 * of a shorter month and is back on the 31st afterwards.
 */
final readonly class Schedule
{
    public const array FREQUENCIES = ['weekly', 'monthly', 'quarterly', 'yearly', 'custom'];

    /** `custom` counts days, so a year of them fits. */
    public const int MAX_INTERVAL = 366;

    public const int MAX_TOTAL = 1200;

    public const string LAST_DAY = '2200-12-31';

    /** Earlier than any day here. */
    public const string BEFORE_ALL = '0001-01-01';

    private const array MONTHS = ['monthly' => 1, 'quarterly' => 3, 'yearly' => 12];

    /**
     * @param  string  $startsOn  the first day, Y-m-d
     * @param  string|null  $endsOn  no day after this one; it need not be one itself
     * @param  int|null  $total  how many days there are
     */
    public function __construct(public string $frequency, public int $interval, public string $startsOn, public ?string $endsOn = null, public ?int $total = null) {}

    /**
     * @param  array{frequency: string, interval?: int, starts_on: string, ends_on?: string|null, total_occurrences?: int|null}  $data  as the API takes it
     */
    public static function fromInput(array $data): self
    {
        return new self($data['frequency'], $data['interval'] ?? 1, $data['starts_on'], $data['ends_on'] ?? null, $data['total_occurrences'] ?? null);
    }

    /** The day with this number. The first one is 0. It does not ask whether the schedule has ended by then. */
    public function day(int $number): string
    {
        $start = CarbonImmutable::parse($this->startsOn, 'UTC');
        $months = self::MONTHS[$this->frequency] ?? null;

        return ($months === null
            ? $start->addDays($this->daysApart() * $number)
            : $start->addMonthsNoOverflow($months * $this->interval * $number))->format('Y-m-d');
    }

    /**
     * The days after one and up to and with another.
     *
     * @return list<string>
     */
    public function between(string $after, string $until): array
    {
        $until = min($until, $this->endsOn ?? self::LAST_DAY, self::LAST_DAY);
        $days = [];
        for ($number = $this->firstAfter($after); ($this->total === null || $number < $this->total) && ($day = $this->day($number)) <= $until; $number++) {
            $days[] = $day;
        }

        return $days;
    }

    /** The first day after this one, or null when the schedule has ended by then. */
    public function next(string $after): ?string
    {
        $number = $this->firstAfter($after);
        $day = $this->total !== null && $number >= $this->total ? null : $this->day($number);

        return $day === null || $day > ($this->endsOn ?? self::LAST_DAY) || $day > self::LAST_DAY ? null : $day;
    }

    /** The last day there is. Null when it goes on. */
    public function last(): ?string
    {
        return match (true) {
            $this->total !== null => $this->day($this->total - 1),
            $this->endsOn !== null => $this->day($this->firstAfter($this->endsOn) - 1),
            default => null,
        };
    }

    /** Later than the database and its readers can say. */
    public function endsTooLate(): bool
    {
        $last = (string) $this->last();

        // The year 10078 comes before 2200 as text.
        return strlen($last) > strlen(self::LAST_DAY) || $last > self::LAST_DAY;
    }

    /** The same days as another one, as far as both go. */
    public function hasRhythmOf(self $other): bool
    {
        return [$this->frequency, $this->interval, $this->startsOn] === [$other->frequency, $other->interval, $other->startsOn];
    }

    /** How many days there are in all. Null when it goes on. */
    public function count(): ?int
    {
        return $this->total ?? ($this->endsOn === null ? null : $this->firstAfter($this->endsOn));
    }

    /**
     * What part of a year lies between two days, as interest counts it: 12 months, 52 weeks, 365 days.
     *
     * @return array{int, int} numerator and denominator
     */
    public function partOfYear(): array
    {
        return isset(self::MONTHS[$this->frequency]) ? [self::MONTHS[$this->frequency] * $this->interval, 12] : [$this->interval, $this->frequency === 'weekly' ? 52 : 365];
    }

    /** The number of the first day after this one. */
    private function firstAfter(string $after): int
    {
        if ($after < $this->startsOn) {
            return 0;
        }
        $start = CarbonImmutable::parse($this->startsOn, 'UTC');
        $end = CarbonImmutable::parse($after, 'UTC');
        $months = self::MONTHS[$this->frequency] ?? null;
        if ($months === null) {
            return intdiv((int) $start->diffInDays($end), $this->daysApart()) + 1;
        }

        // Days of the month aside, so it is right or one too many: the day may not have come yet in that last month.
        $number = intdiv(($end->year - $start->year) * 12 + $end->month - $start->month, $months * $this->interval);

        return $this->day($number) > $after ? $number : $number + 1;
    }

    private function daysApart(): int
    {
        return ($this->frequency === 'weekly' ? 7 : 1) * $this->interval;
    }
}
