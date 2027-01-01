<?php

// The super-admin endpoints under /api/v1/admin and impersonation (app/Modules/Admin). A setting that is there but
// empty counts as not set.
$twoFactor = env('ADMIN_REQUIRE_TWO_FACTOR');

return [
    // A super-admin without two-factor authentication is refused. On in production unless switched off; a value that
    // is neither yes nor no counts as on.
    'require_two_factor' => $twoFactor === null || $twoFactor === ''
        ? env('APP_ENV', 'production') === 'production'
        : filter_var($twoFactor, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? true,

    'impersonation' => [
        // How long a super-admin may act as a user before the session is signed out.
        'minutes' => (int) (env('ADMIN_IMPERSONATION_MINUTES') ?: 30),

        // Where the web app goes once the session is the user's: a path in the web app.
        'redirect_to' => env('ADMIN_IMPERSONATION_REDIRECT_TO') ?: '/app',

        // What the admin may not do as the user, `403 impersonation_forbidden` (Http\Middleware\GuardImpersonation).
        // Everything that changes something outside a workspace is refused unless it is in `allowed`: the profile,
        // the password, two-factor, devices, invitations, and whatever a later module adds at user level. Inside a
        // workspace the admin works as the user would, except for `refused` and every route that asks for a recent
        // second factor (`two-factor.recent`). So a module that adds a sensitive workspace route guards it with
        // `two-factor.recent`, or is named in `refused`. Whatever could outlast the impersonation (a membership, a
        // role, a token) is sensitive.
        //
        // Entries are `[method, path under /api/v1]`. The method is one of HTTP, `write` for every one that changes
        // something, or `*` for any; `*` in a path stands for any part of it. The list is also in the head of
        // /packages/contracts/openapi/admin.yaml.
        'allowed' => [
            ['DELETE', 'impersonation'],
            ['POST', 'workspaces'],          // helping a user through creating one is support work
        ],
        'refused' => [
            ['*', 'admin/*'],                // reads too: the panel belongs to the admin, not to the user
            ['DELETE', 'workspaces/*'],
            ['write', 'members*'],           // inviting, changing and removing members, handing the workspace over
            ['write', 'invites*'],
            ['write', 'roles*'],
            ['write', 'api-tokens*'],
            ['write', 'notification-preferences'], // what somebody is told about outlasts the support
            ['*', 'assistant/*'],            // reads too: a chat is between the user and Claude
        ],
    ],
];
