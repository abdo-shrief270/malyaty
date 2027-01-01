<?php

namespace App\Modules\Forecast\Support;

/** The balance at the end of each day, from today on. */
final readonly class Curve
{
    private const int DAY = 86400;

    /**
     * @param  non-empty-array<string, int>  $points  the balance by day, from today to the last one
     * @param  array<string, array{in: int, out: int, everyday: int, balance: int}>  $months  by `Y-m`; what goes out is not below zero
     * @param  Movement|null  $nextIncome  the first payday after the lowest day
     */
    private function __construct(public array $points, public array $months, public string $lowestOn, public ?Movement $nextIncome) {}

    /**
     * @param  list<Movement>  $movements  those that count, in the order of their days
     * @param  int  $perDay  what is spent on each day after today besides
     */
    public static function of(Outlook $outlook, array $movements, int $perDay = 0): self
    {
        $byDay = [];
        foreach ($movements as $movement) {
            $on = $movement->on($outlook->today);
            $byDay[$on]['in'] = Sum::of($byDay[$on]['in'] ?? 0, max((int) $movement->worth, 0));
            $byDay[$on]['out'] = Sum::of($byDay[$on]['out'] ?? 0, max(-(int) $movement->worth, 0));
        }

        $points = $months = [];
        $balance = $outlook->inAccounts;
        $lowestOn = $outlook->today;
        // Plain days in UTC, where each has 24 hours.
        for ($time = (int) strtotime("{$outlook->today} UTC"); ($on = gmdate('Y-m-d', $time)) <= $outlook->until; $time += self::DAY) {
            [$in, $out, $everyday] = [$byDay[$on]['in'] ?? 0, $byDay[$on]['out'] ?? 0, $on === $outlook->today ? 0 : $perDay];
            $balance = $points[$on] = Sum::of($balance, $in, -$out, -$everyday);
            $lowestOn = $balance < $points[$lowestOn] ? $on : $lowestOn;

            $month = $months[$key = substr($on, 0, 7)] ?? ['in' => 0, 'out' => 0, 'everyday' => 0];
            $months[$key] = ['in' => Sum::of($month['in'], $in), 'out' => Sum::of($month['out'], $out), 'everyday' => Sum::of($month['everyday'], $everyday), 'balance' => $balance];
        }
        /** @var non-empty-array<string, int> $points */

        return new self($points, $months, $lowestOn, self::payday($movements, $lowestOn, $outlook->today));
    }

    /**
     * The first salary or other income that repeats after a day.
     *
     * @param  list<Movement>  $movements  those that count, in the order of their days
     */
    public static function payday(array $movements, string $after, string $today): ?Movement
    {
        return array_find($movements, fn (Movement $movement) => $movement->isPayday && $movement->comesIn() && $movement->on($today) > $after);
    }

    public function lowest(): int
    {
        return $this->points[$this->lowestOn];
    }

    public function end(): int
    {
        return $this->points[array_key_last($this->points)];
    }
}
