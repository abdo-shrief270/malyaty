<?php

namespace App\Modules\Calendar\Listeners;

use App\Modules\Auth\Events\AccessRevoked;
use App\Modules\Calendar\Actions\EndFeeds;

/** An address opens the calendar without a sign-in, so it must not outlive the password it was made with. */
final class EndFeedsWithAccess
{
    public function __construct(private readonly EndFeeds $end) {}

    public function handle(AccessRevoked $event): void
    {
        $this->end->handle($event->userId);
    }
}
