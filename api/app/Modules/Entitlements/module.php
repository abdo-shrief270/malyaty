<?php

use App\Modules\Entitlements\EntitlementsServiceProvider;

// Plans, quotas, which modules a workspace has on, and the capabilities the clients build their UI from (WP-004).
// A platform module: always on, never listed as a feature.
return [
    'key' => 'entitlements',
    'system' => true,
    'requires' => ['tenancy'],
    'permissions' => [
        // See the features page and the usage against the plan.
        'entitlements.view',
        // Switch modules on and off for the workspace.
        'entitlements.manage',
    ],
    'providers' => [EntitlementsServiceProvider::class],
];
