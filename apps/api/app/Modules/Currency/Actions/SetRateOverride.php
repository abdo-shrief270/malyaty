<?php

namespace App\Modules\Currency\Actions;

use App\Modules\Currency\Models\ExchangeRate;
use App\Modules\Currency\Support\OverrideLock;
use App\Modules\Kernel\Activity\ActivityLogger;
use Illuminate\Support\Facades\DB;

/**
 * Sets the bound workspace's own rate for a pair on a day. A pair has one per day whichever way round, so an override
 * in the other direction is replaced.
 */
final class SetRateOverride
{
    public function __construct(private readonly OverrideLock $lock, private readonly ActivityLogger $activity) {}

    /**
     * @param  string  $rate  one unit of `$base` in `$quote`, eight decimals
     */
    public function handle(string $on, string $base, string $quote, string $rate): ExchangeRate
    {
        return DB::transaction(function () use ($on, $base, $quote, $rate): ExchangeRate {
            $override = $this->lock->find($on, $base, $quote) ?? new ExchangeRate(['rate_on' => $on]);
            $override->fill(['base' => $base, 'quote' => $quote, 'rate' => $rate]);

            if ($override->isDirty()) {
                $changes = ['rate_on' => $on, 'base' => $base, 'quote' => $quote, ...ActivityLogger::changes($override)];
                $override->save();
                $this->activity->record('exchange_rate.overridden', $override, $changes);
            }

            return $override;
        });
    }
}
