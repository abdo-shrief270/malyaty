<?php

use App\Modules\Scheduled\ScheduledServiceProvider;

// What repeats: a salary, the rent, bills and subscriptions (WP-201). README.md says what is built, what other modules use and
// what is left for later.
return [
    'key' => 'scheduled',
    'core' => false,
    'workspace_types' => ['personal', 'business'],
    'requires' => ['tenancy', 'accounts', 'categories', 'contacts', 'transactions', 'dashboard', 'notifications'],
    'permissions' => [
        'scheduled.view',
        'scheduled.create',
        // `update` (with pausing, confirming and skipping) and `delete` reach what the member made.
        'scheduled.update',
        'scheduled.delete',
        // Both on every shared one. Never somebody else's private one.
        'scheduled.manage',
    ],
    'nav' => [
        ['key' => 'scheduled', 'route' => '/app/scheduled', 'icon' => 'calendar-clock', 'order' => 30, 'permission' => 'scheduled.view'],
    ],
    'widgets' => [
        ['key' => 'upcoming', 'size' => 'md', 'permission' => 'scheduled.view'],
    ],
    'providers' => [ScheduledServiceProvider::class],
];
