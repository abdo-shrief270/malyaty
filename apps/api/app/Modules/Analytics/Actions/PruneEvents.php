<?php

namespace App\Modules\Analytics\Actions;

use App\Modules\Analytics\Models\ProductEvent;
use App\Modules\Analytics\Support\Days;

/** Removes the events that are older than they are kept. */
final class PruneEvents
{
    /** @return int how many */
    public function handle(): int
    {
        return ProductEvent::query()->toBase()->where('occurred_at', '<', Days::add(Days::today(), -ProductEvent::KEPT_DAYS)->utc())->delete();
    }
}
