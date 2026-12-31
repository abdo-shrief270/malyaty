<?php

use App\Modules\Dashboard\DashboardServiceProvider;

// The data of the widgets on the home screen (WP-107). A core module: always on. README.md says how a module gives its
// widget data. It has no permission key: what a member sees here is decided by the permissions of the widgets.
return [
    'key' => 'dashboard',
    'core' => true,
    'requires' => ['tenancy', 'entitlements', 'accounts', 'contacts', 'transactions'],
    'nav' => [
        // Both apps have a home of their own as well, and show it once.
        ['key' => 'dashboard', 'route' => '/app', 'icon' => 'home', 'order' => 10, 'permission' => null],
    ],
    'providers' => [DashboardServiceProvider::class],
];
