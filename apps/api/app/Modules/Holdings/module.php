<?php

use App\Modules\Holdings\HoldingsServiceProvider;

// What people own besides money in accounts, and the net worth (WP-202). See README.md.
//
// Net worth reads balances, dues and rates and, while their modules are on, the loans and instalments of `scheduled` and the days to pay of `credit_cards`. Certificates
// plan their payouts with `scheduled`. Neither is in `requires`, which would switch it on for everybody who writes down their car: a named exception to golden rule 5.
return [
    'key' => 'holdings',
    'requires' => ['tenancy', 'accounts', 'contacts', 'transactions', 'reports', 'dashboard'],
    'permissions' => [
        // Also the net worth and the prices of gold and silver.
        'holdings.view',
        'holdings.create',
        // Both reach the holdings the member added.
        'holdings.update',
        'holdings.delete',
        // Every one that is not somebody's private one, and the workspace's own price of gold.
        'holdings.manage',
    ],
    'nav' => [
        ['key' => 'holdings', 'route' => '/app/worth', 'icon' => 'gem', 'order' => 58, 'permission' => 'holdings.view'],
    ],
    'widgets' => [
        ['key' => 'net_worth', 'size' => 'md', 'permission' => 'holdings.view'],
    ],
    'providers' => [HoldingsServiceProvider::class],
];
