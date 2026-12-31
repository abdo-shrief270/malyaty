<?php

use App\Modules\PeopleLedger\PeopleLedgerServiceProvider;

// Money lent and borrowed, and who owes what (WP-203). README.md says how a loan is put together.
return [
    'key' => 'people_ledger',
    'requires' => ['tenancy', 'entitlements', 'categories', 'contacts', 'transactions', 'dashboard'],
    // Next to those of dues and transactions: a loan is a due, and usually a transaction.
    'permissions' => ['people_ledger.view', 'people_ledger.create', 'people_ledger.delete'],
    'nav' => [
        ['key' => 'people', 'route' => '/app/people', 'icon' => 'handshake', 'order' => 60, 'permission' => 'people_ledger.view'],
    ],
    'widgets' => [
        // The first contacts of GET /people-balances.
        ['key' => 'people_balances', 'size' => 'md', 'permission' => 'people_ledger.view'],
    ],
    'quick_actions' => ['loan.create'],
    'providers' => [PeopleLedgerServiceProvider::class],
];
