<?php

use App\Modules\Ai\AiServiceProvider;

// The one way out to the Claude API (docs/01-architecture.md §15): the client, the user's agreement that what they write
// is sent there, what each call used, and the limit a super-admin sets for all of it. A platform module. README.md says how other modules ask something.
return [
    'key' => 'ai',
    'system' => true,
    'requires' => ['auth', 'tenancy', 'entitlements', 'admin'],
    'providers' => [AiServiceProvider::class],
];
