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

        // Refused while impersonating, as `[method, path under /api/v1]`; `*` stands for any method. Every route
        // that asks for a recent second factor (`two-factor.recent`) and handing a workspace to another owner are
        // refused as well. Signing out and ending the impersonation are always possible. A module that adds a
        // sensitive route either guards it with `two-factor.recent` or is named here.
        'refused' => [
            ['*', 'admin/*'],                // the panel belongs to the admin, not to the user
            ['PATCH', 'me'],                 // the profile, the password and, later, the email
            ['DELETE', 'me'],                // deleting the account
            ['POST', 'auth/*'],              // two-factor changes, password resets, verification, another sign-in
            ['DELETE', 'me/devices/*'],      // the user's devices are signed out from the panel, with an audit row
            ['DELETE', 'workspaces/*'],
            ['POST', 'invites/*/accept'],
            ['POST', 'api-tokens'],
        ],
    ],
];
