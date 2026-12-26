<?php

use App\Modules\Accounts\AccountsServiceProvider;

// Accounts and their balances (WP-102). A core module: always on. README.md says what other modules use.
// It also uses the classes of `multi_currency`, which work while that module is off. Requiring it here would stop
// workspaces from switching it off.
return [
    'key' => 'accounts',
    'core' => true,
    'requires' => ['tenancy', 'entitlements'],
    'permissions' => [
        'accounts.view',
        'accounts.create',
        // `update` and `delete` reach the accounts the member created.
        'accounts.update',
        'accounts.delete',
        // Change and delete every shared account. Never somebody else's private one.
        'accounts.manage',
    ],
    'nav' => [
        ['key' => 'accounts', 'route' => '/app/accounts', 'icon' => 'wallet', 'order' => 60, 'permission' => 'accounts.view'],
    ],
    'widgets' => [
        // The totals of GET /accounts.
        ['key' => 'account_balances', 'size' => 'sm', 'permission' => 'accounts.view'],
    ],
    'providers' => [AccountsServiceProvider::class],
];
