<?php

use App\Modules\Budgets\BudgetsServiceProvider;

// How a workspace plans its spending: limits, envelopes or parts of the income, and budgets for projects and cost centers
// (WP-206). README.md says what counts and how the numbers are made.
return [
    'key' => 'budgets',
    'requires' => ['tenancy', 'entitlements', 'categories', 'transactions', 'reports', 'dashboard', 'notifications'],
    'permissions' => [
        'budgets.view',
        'budgets.create',
        // Both reach the budgets the member made. `update` also fills envelopes, which belong to everybody.
        'budgets.update',
        'budgets.delete',
        // Every budget, the mode, and all limits at once.
        'budgets.manage',
    ],
    'nav' => [
        ['key' => 'budgets', 'route' => '/app/budgets', 'icon' => 'gauge', 'order' => 40, 'permission' => 'budgets.view'],
    ],
    'widgets' => [
        ['key' => 'budgets', 'size' => 'md', 'permission' => 'budgets.view'],
    ],
    'providers' => [BudgetsServiceProvider::class],
];
