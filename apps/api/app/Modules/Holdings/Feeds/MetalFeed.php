<?php

namespace App\Modules\Holdings\Feeds;

use App\Modules\Currency\Feeds\RateFeedUnavailable;

/** A source of what an ounce of gold and silver costs on the world market. Actions\UpdateMetalPrices decides what of it is usable. */
interface MetalFeed
{
    /** A short name, stored with every price as its `source` (at most 32 characters). */
    public function name(): string;

    /**
     * Every day of a range, both included, or the latest ones without a range.
     *
     * @return list<OuncePrice>
     *
     * @throws RateFeedUnavailable when the source gives nothing to read
     */
    public function prices(?string $from = null, ?string $to = null): array;
}
