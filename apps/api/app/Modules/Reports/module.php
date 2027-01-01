<?php

use App\Modules\Reports\ReportsServiceProvider;

// Reports by category, over time and of the cash flow, and the two widgets made of them (WP-107). A core module: always on.
// Also the report a member puts together and the files made of it (WP-304).
//
// It also converts with Currency's ExchangeRates, which works while `multi_currency` is off. That module is not in
// `requires`: a core module that requires it would keep every workspace from switching it off.
return [
    'key' => 'reports',
    'core' => true,
    'requires' => ['tenancy', 'accounts', 'categories', 'contacts', 'transactions', 'dashboard', 'attachments'],
    'permissions' => [
        'reports.view',
    ],
    'nav' => [
        ['key' => 'reports', 'route' => '/app/reports', 'icon' => 'chart-pie', 'order' => 80, 'permission' => 'reports.view'],
    ],
    'widgets' => [
        // Income, expenses and what is left this month, beside the month before.
        ['key' => 'month_summary', 'size' => 'md', 'permission' => 'reports.view'],
        // The five biggest expenses of this month.
        ['key' => 'top_categories', 'size' => 'md', 'permission' => 'reports.view'],
    ],
    'providers' => [ReportsServiceProvider::class],
];
