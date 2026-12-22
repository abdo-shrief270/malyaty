<?php

namespace App\Modules\Currency\Feeds;

/** One rate as its source gave it, not checked yet. `rate` is the number as it was written, never a float. */
final readonly class FeedRate
{
    public function __construct(public string $date, public string $base, public string $quote, public string $rate) {}
}
