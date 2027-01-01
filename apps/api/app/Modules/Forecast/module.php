<?php

use App\Modules\Forecast\ForecastServiceProvider;

// What can be spent until the next income, and the balance of the days to come (WP-302). README.md says what counts, and how a
// module adds what it expects.
//
// It reads Goals while that module is on. Goals is not in `requires`, because the forecast works without it: a named exception to golden rule 5, as
// `multi_currency` is for every module that converts.
return [
    'key' => 'forecast',
    'requires' => ['tenancy', 'accounts', 'categories', 'contacts', 'transactions', 'reports', 'dashboard', 'scheduled'],
    'permissions' => [
        'forecast.view',
        // The settings of the workspace.
        'forecast.manage',
    ],
    'nav' => [
        ['key' => 'forecast', 'route' => '/app/ahead', 'icon' => 'trending-up', 'order' => 36, 'permission' => 'forecast.view'],
    ],
    'widgets' => [
        ['key' => 'safe_to_spend', 'size' => 'lg', 'permission' => 'forecast.view'],
        ['key' => 'forecast_chart', 'size' => 'lg', 'permission' => 'forecast.view'],
    ],
    // Told by Listeners\SwitchOnWithScheduledItem, for every module that names it.
    'auto_enable_on' => ['scheduled_item.created'],
    'providers' => [ForecastServiceProvider::class],
];
