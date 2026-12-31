<?php

namespace App\Modules\Currency\Actions;

use App\Modules\Currency\Support\OverrideLock;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Http\Errors\ApiException;
use Illuminate\Support\Facades\DB;

/** Removes the bound workspace's own rate for a pair on a day, whichever way round it was set. The feed counts again. */
final class RemoveRateOverride
{
    public function __construct(private readonly OverrideLock $lock, private readonly ActivityLogger $activity) {}

    public function handle(string $on, string $base, string $quote): void
    {
        DB::transaction(function () use ($on, $base, $quote): void {
            $override = $this->lock->find($on, $base, $quote) ?? throw ApiException::notFound();

            $override->delete();
            $this->activity->record('exchange_rate.override_removed', $override, $override->only(['rate_on', 'base', 'quote', 'rate']));
        });
    }
}
