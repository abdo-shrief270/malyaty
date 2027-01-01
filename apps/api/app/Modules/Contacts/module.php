<?php

use App\Modules\Contacts\ContactsServiceProvider;

// Clients, vendors, employees and people in one list, and what is owed between them and the workspace (WP-104). A core
// module: always on. README.md says what other modules use.
//
// It also calculates with Currency's ExchangeRates and Currencies, which work while `multi_currency` is off. That module
// is not in `requires`: a core module that requires it would keep every workspace from switching it off.
return [
    'key' => 'contacts',
    'core' => true,
    'requires' => ['tenancy', 'attachments', 'notifications'],
    'permissions' => [
        // `update` and `delete` reach the member's own ones only; `manage` makes that everybody's.
        'contacts.view',
        'contacts.create',
        'contacts.update',
        'contacts.delete',
        'contacts.manage',
        // Dues have keys of their own: who may look up a phone number need not see who owes what.
        'dues.view',
        'dues.create',
        'dues.update',
        'dues.delete',
        'dues.manage',
    ],
    'nav' => [
        ['key' => 'contacts', 'route' => '/app/contacts', 'icon' => 'users', 'order' => 70, 'permission' => 'contacts.view'],
        // A role may have the dues without the contacts.
        ['key' => 'dues', 'route' => '/app/dues', 'icon' => 'hand-coins', 'order' => 75, 'permission' => 'dues.view'],
    ],
    'widgets' => [
        // The totals of GET /dues, one tile for each direction.
        ['key' => 'dues_receivable', 'size' => 'sm', 'permission' => 'dues.view'],
        ['key' => 'dues_payable', 'size' => 'sm', 'permission' => 'dues.view'],
    ],
    // An amount somebody owes the workspace. Who may not add dues does not get it.
    'quick_actions' => ['dues.receivable'],
    'providers' => [ContactsServiceProvider::class],
];
