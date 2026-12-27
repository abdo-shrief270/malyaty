<?php

namespace App\Modules\Reports\Support;

/** One month or week of a period, with only the days that are in the period. */
final readonly class Bucket
{
    /**
     * @param  string  $key  the first day of the whole month or week, which is what Interval::sql() gives
     */
    public function __construct(public string $key, public string $from, public string $to, public bool $isPartial) {}

    /**
     * @return array{from: string, to: string, is_partial: bool}
     */
    public function toArray(): array
    {
        return ['from' => $this->from, 'to' => $this->to, 'is_partial' => $this->isPartial];
    }
}
