<?php

use App\Modules\Transactions\TransactionsServiceProvider;

// Income, expenses and transfers, their workflow, and templates (WP-106). A core module: always on. README.md says what
// other modules use.
//
// It also calculates with Currency's ExchangeRates, which works while `multi_currency` is off. That module is not in
// `requires`: a core module that requires it would keep every workspace from switching it off.
return [
    'key' => 'transactions',
    'core' => true,
    'requires' => ['tenancy', 'accounts', 'categories', 'contacts', 'attachments'],
    'permissions' => [
        'transactions.view',
        // Recording, in any account the member sees, and making templates.
        'transactions.create',
        // `update` (with submitting and posting) and `delete` (with voiding) reach what the member recorded.
        'transactions.update',
        'transactions.delete',
        // Both on every shared one. Never somebody else's private one.
        'transactions.manage',
    ],
    'nav' => [
        ['key' => 'transactions', 'route' => '/app/transactions', 'icon' => 'arrow-left-right', 'order' => 20, 'permission' => 'transactions.view'],
    ],
    'widgets' => [
        // The first page of GET /transactions.
        ['key' => 'recent_transactions', 'size' => 'md', 'permission' => 'transactions.view'],
    ],
    'quick_actions' => ['transaction.expense', 'transaction.income', 'transaction.transfer'],
    // The fields for project, cost center, department and branch are in the manifests of the modules that own them.
    'providers' => [TransactionsServiceProvider::class],
];
