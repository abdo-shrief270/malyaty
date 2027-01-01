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

    /**
     * What it cost as far as it is known, and what the limit counts: a call without a price at the dearest one in the list,
     * so that a new model cannot run past the limit unseen. One that says nothing of what it used adds nothing.
     *
     * @return array{known: int, counted: int} millionths of a US dollar
     */
    public function spent(): array
    {
        $row = $this->jobs()->toBase()->selectRaw('sum(cost_micros) as known, sum(input_tokens) filter (where cost_micros is null) as input, sum(output_tokens) filter (where cost_micros is null) as output')->first();
        $prices = array_values((array) config('ai.prices'));
        $dearest = fn (int $kind): float => max([0.0, ...array_column($prices, $kind)]);
        $known = (int) $row?->known;

        return ['known' => $known, 'counted' => $known + (int) ceil((int) $row?->input * $dearest(0) + (int) $row?->output * $dearest(1))];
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
