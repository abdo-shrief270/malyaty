<?php

use App\Modules\SharedExpenses\SharedExpensesServiceProvider;

// Expenses that were paid for several people (WP-203). README.md says how one is put together.
return [
    'key' => 'shared_expenses',
    'requires' => ['tenancy', 'entitlements', 'categories', 'contacts', 'transactions', 'people_ledger'],
    'workspace_types' => ['personal'],
    // Next to those of dues and transactions, which it makes and changes.
    'permissions' => [
        'shared_expenses.view',
        'shared_expenses.create',
        // Both reach the ones the member made; `manage` makes that everybody's.
        'shared_expenses.update',
        'shared_expenses.delete',
        'shared_expenses.manage',
    ],
    'nav' => [
        ['key' => 'shared_expenses', 'route' => '/app/shared-expenses', 'icon' => 'split', 'order' => 65, 'permission' => 'shared_expenses.view'],
    ],
    'quick_actions' => ['shared_expense.create'],
    'providers' => [SharedExpensesServiceProvider::class],
];
