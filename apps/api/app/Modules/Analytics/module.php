<?php

use App\Modules\Analytics\AnalyticsServiceProvider;

// How many people come, how far they get, who comes back and what they use (WP-604): one table of events, the endpoint the
// clients send to, and the numbers of the super-admin panel. A platform module: always on, never listed as a feature. It
// reads tables of the core modules and of Invoicing too; a platform module only requires others of its kind.
return [
    'key' => 'analytics',
    'system' => true,
    'requires' => ['auth', 'tenancy', 'admin'],
    'providers' => [AnalyticsServiceProvider::class],
];
