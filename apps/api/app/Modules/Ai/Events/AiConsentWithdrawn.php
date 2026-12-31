<?php

namespace App\Modules\Ai\Events;

/** The user does not want to use the model any more. Modules that keep what was said with it delete that. */
final readonly class AiConsentWithdrawn
{
    public function __construct(public string $userId) {}
}
