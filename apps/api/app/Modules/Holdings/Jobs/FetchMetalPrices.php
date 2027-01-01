<?php

namespace App\Modules\Holdings\Jobs;

use App\Modules\Currency\Feeds\RateFeedUnavailable;
use App\Modules\Holdings\Actions\UpdateMetalPrices;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** The daily fetch of the prices of gold and silver, which belongs to no workspace. As Currency\Jobs\FetchExchangeRates: until it works, the price of the day before counts. */
final class FetchMetalPrices implements ShouldQueue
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

    public function handle(UpdateMetalPrices $update): void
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
