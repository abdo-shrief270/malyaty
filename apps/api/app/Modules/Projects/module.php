<?php

use App\Modules\Projects\ProjectsServiceProvider;

// Work for clients: projects, their milestones and what they bring in (WP-204). README.md says what invoicing and time
// tracking build on.
return [
    'key' => 'projects',
    'requires' => ['tenancy', 'entitlements', 'contacts', 'transactions', 'reports', 'dashboard'],
    'permissions' => [
        'projects.view',
        'projects.create',
        // Both reach the projects the member made, with their milestones; `manage` makes that everybody's.
        'projects.update',
        'projects.delete',
        'projects.manage',
    ],
    'nav' => [
        ['key' => 'projects', 'route' => '/app/projects', 'icon' => 'briefcase', 'order' => 52, 'permission' => 'projects.view'],
    ],
    'widgets' => [
        // The first page of GET /projects?filter[status]=active.
        ['key' => 'projects_active', 'size' => 'md', 'permission' => 'projects.view'],
    ],
    'fields' => ['transaction.project'],
    'providers' => [ProjectsServiceProvider::class],
];
