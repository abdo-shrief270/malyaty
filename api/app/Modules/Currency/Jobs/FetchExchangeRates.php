<?php

namespace App\Modules\Currency\Jobs;

use App\Modules\Currency\Actions\UpdateExchangeRates;
use App\Modules\Currency\Feeds\RateFeedUnavailable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * The daily fetch of the exchange rates (docs/01-architecture.md §19), scheduled by the module's provider. It belongs
 * to no workspace. When the feed fails it is reported and tried again later, for about seven hours; until it works the
 * rates of the day before count.
 */
final class FetchExchangeRates implements ShouldQueue
{
    use Queueable;

    private const int LONGEST_WAIT = 6 * 3600;

    public int $tries = 6;

    public int $timeout = 50;

    /**
     * @return list<int> seconds
     */
    public function backoff(): array
    {
        return [60, 300, 1800, 7200, 14400];
    }

    public function handle(UpdateExchangeRates $update): void
    {
        try {
            $update->handle();
        } catch (RateFeedUnavailable $e) {
            // The source said when to come back. The last attempt fails like any other.
            if ($e->retryAfter === null || $this->job === null || $this->attempts() >= $this->tries) {
                throw $e;
            }

            report($e);
            $this->release(max(60, min(self::LONGEST_WAIT, $e->retryAfter)));
        }
    }
}
