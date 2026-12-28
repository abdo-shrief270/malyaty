<?php

use App\Modules\Tenancy\TenancyServiceProvider;

// Workspaces, their members and roles, and the activity log (WP-003). A platform module: always on, never listed
// as a feature.
return [
    'key' => 'tenancy',
    'system' => true,
    'requires' => ['auth'],
    'permissions' => [
        // See the workspace, its members and its roles.
        'tenancy.view',
        // Change the workspace settings, invite and remove members, edit roles, read the activity log.
        'tenancy.manage',
        // Delete the workspace or hand it to another member.
        'tenancy.delete',
    ],
    'owner_only_permissions' => ['tenancy.delete'],
    'providers' => [TenancyServiceProvider::class],
];
