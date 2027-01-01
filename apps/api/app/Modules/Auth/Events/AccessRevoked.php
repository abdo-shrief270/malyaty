<?php

namespace App\Modules\Auth\Events;

/**
 * Whatever was opened for a user before is closed: their password is a new one, or they were signed out everywhere. A module that gives out another way in, such as
 * an address that needs no sign-in, ends it when it hears this. Raised inside the transaction, so that both happen or neither.
 */
final readonly class AccessRevoked
{
    public function __construct(public string $userId) {}
}
