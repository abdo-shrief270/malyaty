<?php

use App\Modules\Admin\AdminServiceProvider;

// The super-admin endpoints under /api/v1/admin (WP-007): users, workspaces, plans and quotas, module flags,
// impersonation and the admin audit log. The panel itself is the Nuxt app under /admin. A platform module: always
// on, never listed as a feature. It declares no permission keys: who may enter is not a matter of a workspace role
// but of `users.super_admin_at`, which only the `admin:grant` command sets.
return [
    'key' => 'admin',
    'system' => true,
    'requires' => ['auth', 'tenancy', 'entitlements'],
    'providers' => [AdminServiceProvider::class],
];
