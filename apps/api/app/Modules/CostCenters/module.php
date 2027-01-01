<?php

use App\Modules\CostCenters\CostCentersServiceProvider;

// Cars and other things with running costs: what they cost, fuel and odometer, and what is to be remembered (WP-205). See
// README.md.
return [
    'key' => 'cost_centers',
    'requires' => ['tenancy', 'accounts', 'categories', 'contacts', 'transactions', 'reports', 'dashboard'],
    'permissions' => [
        'cost_centers.view',
        // Makes cost centers, and logs and reminders on every one of them.
        'cost_centers.create',
        // Both reach what the member made. `update` also marks any reminder as done or puts it off.
        'cost_centers.update',
        'cost_centers.delete',
        // Everything of everybody.
        'cost_centers.manage',
    ],
    'nav' => [
        ['key' => 'cost_centers', 'route' => '/app/assets', 'icon' => 'car', 'order' => 57, 'permission' => 'cost_centers.view'],
    ],
    'widgets' => [
        ['key' => 'asset_reminders', 'size' => 'md', 'permission' => 'cost_centers.view'],
    ],
    'quick_actions' => ['asset_log.create'],
    'fields' => ['transaction.cost_center'],
    'providers' => [CostCentersServiceProvider::class],
];
