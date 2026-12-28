<?php

use App\Modules\Auth\AuthServiceProvider;

// Users and how they sign in (WP-002). A platform module: always on, never listed as a feature. Its routes work
// on the user, not on a workspace, so it declares no permission keys.
return [
    'key' => 'auth',
    'system' => true,
    'providers' => [AuthServiceProvider::class],
];
