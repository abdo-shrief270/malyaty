<?php

// The super-admin endpoints under /api/v1/admin and impersonation (app/Modules/Admin).
return [
    // A super-admin without two-factor authentication is refused. On in production unless switched off.
    'require_two_factor' => (bool) env('ADMIN_REQUIRE_TWO_FACTOR', env('APP_ENV', 'production') === 'production'),

    'impersonation' => [
        // How long a super-admin may act as a user before the session is signed out.
        'minutes' => (int) env('ADMIN_IMPERSONATION_MINUTES', 30),

        // Where the web app goes once the session is the user's: a path in the web app.
        'redirect_to' => env('ADMIN_IMPERSONATION_REDIRECT_TO', '/app'),

        // What the admin may not do as the user, `403 impersonation_forbidden` (Http\Middleware\GuardImpersonation).
        // Everything that changes something outside a workspace is refused unless it is in `allowed`: the profile,
        // the password, two-factor, devices, invitations, and whatever a later module adds at user level. Inside a
        // workspace the admin works as the user would, except for `refused`, handing the workspace over, and every
        // route that asks for a recent second factor (`two-factor.recent`). So a module that adds a sensitive
        // workspace route guards it with `two-factor.recent`, or is named in `refused`.
        //
        // Entries are `[method, path under /api/v1]`; `*` stands for any method, or any part of a path.
        'allowed' => [
            ['DELETE', 'impersonation'],
            ['POST', 'workspaces'],          // helping a user through creating one is support work
        ],
        'refused' => [
            ['*', 'admin/*'],                // reads too: the panel belongs to the admin, not to the user
            ['DELETE', 'workspaces/*'],
            ['POST', 'api-tokens*'],
        ],
    ],
];
