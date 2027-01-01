<?php

namespace App\Modules\Holdings\Feeds;

/** What an ounce of a metal cost on a day, as its source gave it. `price` is the number as it was written, never a float. */
final readonly class OuncePrice
{
    public function __construct(public string $date, public string $metal, public string $currency, public string $price) {}
}
