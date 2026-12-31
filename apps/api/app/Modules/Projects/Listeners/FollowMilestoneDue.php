<?php

namespace App\Modules\Projects\Listeners;

use App\Modules\Contacts\Events\DueSettledAmountChanged;
use App\Modules\Projects\Models\Milestone;
use App\Modules\Projects\Support\MilestoneBilling;

/** In the transaction of the payment and after its due was locked, wherever the payment was made. */
final class FollowMilestoneDue
{
    public function __construct(private readonly MilestoneBilling $billing) {}

    public function handle(DueSettledAmountChanged $event): void
    {
        if ($event->due->origin_type === (new Milestone)->getMorphClass()) {
            $this->billing->follow($event->due);
        }
    }
}
