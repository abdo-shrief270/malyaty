<?php

use App\Modules\Ai\AiServiceProvider;

// The one way out to the Claude API (docs/01-architecture.md §15): the client, the user's agreement that what they write
// is sent there, and what each call used. A platform module. README.md says how other modules ask something.
return [
    'key' => 'ai',
    'system' => true,
    'requires' => ['auth', 'tenancy'],
    'providers' => [AiServiceProvider::class],
];
