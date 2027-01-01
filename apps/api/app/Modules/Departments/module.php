<?php

use App\Modules\Departments\DepartmentsServiceProvider;

// Departments of a company, and what each of them spent (WP-207). See README.md.
return [
    'key' => 'departments',
    'requires' => ['tenancy', 'contacts', 'transactions', 'reports'],
    'workspace_types' => ['business'],
    'permissions' => [
        'departments.view',
        'departments.create',
        // Both reach what the member made.
        'departments.update',
        'departments.delete',
        // Everything of everybody.
        'departments.manage',
    ],
    'nav' => [
        ['key' => 'departments', 'route' => '/app/departments', 'icon' => 'network', 'order' => 63, 'permission' => 'departments.view'],
    ],
    'fields' => ['transaction.department'],
    'providers' => [DepartmentsServiceProvider::class],
];
