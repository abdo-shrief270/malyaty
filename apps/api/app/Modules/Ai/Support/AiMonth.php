<?php

namespace App\Modules\Ai\Support;

use App\Modules\Ai\Models\AiJob;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/** A calendar month in the timezone of the platform (`product.defaults.timezone`), and the calls to Claude in it. */
final readonly class AiMonth
{
    /** @param  string  $key  "2026-12" */
    private function __construct(public string $key, private Carbon $start) {}

    public static function current(): self
    {
        return self::of(Carbon::now(self::timezone())->format('Y-m'));
    }

    public static function of(string $key): self
    {
        return new self($key, Carbon::parse($key.'-01', self::timezone()));
    }

    public static function timezone(): string
    {
        return (string) config('product.defaults.timezone');
    }

    /** @return Builder<AiJob> */
    public function jobs(): Builder
    {
        return AiJob::query()
            ->where('created_at', '>=', $this->start->copy()->utc())
            ->where('created_at', '<', $this->start->copy()->addMonth()->utc());
    }

    public function spent(): int
    {
        return (int) $this->jobs()->sum('cost_micros');
    }

    /** @return list<string> its days up to today */
    public function days(): array
    {
        $last = min($this->start->copy()->endOfMonth()->toDateString(), Carbon::now(self::timezone())->toDateString());
        $days = [];
        for ($day = $this->start->copy(); $day->toDateString() <= $last; $day->addDay()) {
            $days[] = $day->toDateString();
        }

        return $days;
    }
}
