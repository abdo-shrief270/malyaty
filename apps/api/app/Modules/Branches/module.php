<?php

use App\Modules\Branches\BranchesServiceProvider;

// Branches of a company: what came in and went out in each, and its accounts (WP-207). See README.md.
return [
    'key' => 'branches',
    'requires' => ['tenancy', 'accounts', 'contacts', 'transactions', 'reports'],
    'workspace_types' => ['business'],
    'permissions' => [
        'branches.view',
        'branches.create',
        // Both reach what the member made.
        'branches.update',
        'branches.delete',
        // Everything of everybody.
        'branches.manage',
    ],
    'nav' => [
        ['key' => 'branches', 'route' => '/app/branches', 'icon' => 'store', 'order' => 62, 'permission' => 'branches.view'],
    ],
    'fields' => ['transaction.branch'],
    'providers' => [BranchesServiceProvider::class],
];
