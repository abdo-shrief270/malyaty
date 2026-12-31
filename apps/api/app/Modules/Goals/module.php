<?php

use App\Modules\Goals\GoalsServiceProvider;

// What people save for, and what they put aside for it (WP-206). See README.md.
return [
    'key' => 'goals',
    'requires' => ['tenancy', 'accounts', 'contacts', 'transactions', 'dashboard'],
    'permissions' => [
        'goals.view',
        // Makes goals, and puts money aside for every goal.
        'goals.create',
        // Both reach the goals the member made.
        'goals.update',
        'goals.delete',
        // Every goal, and every contribution.
        'goals.manage',
    ],
    'nav' => [
        ['key' => 'goals', 'route' => '/app/goals', 'icon' => 'target', 'order' => 45, 'permission' => 'goals.view'],
    ],
    'widgets' => [
        ['key' => 'goals', 'size' => 'md', 'permission' => 'goals.view'],
    ],
    'quick_actions' => ['goal.contribution'],
    'providers' => [GoalsServiceProvider::class],
];
