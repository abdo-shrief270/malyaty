<?php

use App\Modules\Holdings\HoldingsServiceProvider;

// What people own besides money in accounts, and the net worth (WP-202). See README.md.
//
// Net worth reads balances, dues, rates and, when `scheduled` is on, plans the payouts of certificates. That module is not in
// `requires`, which would switch it on for everybody who writes down their car.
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
