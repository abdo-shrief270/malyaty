<?php

// The `summary` of an audit entry: its action in words, by action key.
return [
    'actions' => [
        'super_admin' => [
            'granted' => 'Super-admin granted',
            'revoked' => 'Super-admin revoked',
        ],
        'user' => [
            'signed_out_everywhere' => 'User signed out everywhere',
            'device_revoked' => 'Device signed out',
            'suspended' => 'User suspended',
            'restored' => 'User restored',
        ],
        'workspace' => [
            'plan_changed' => 'Plan changed',
            'module_enabled' => 'Module switched on',
            'module_disabled' => 'Module switched off',
            'closed' => 'Workspace closed',
            'restored' => 'Workspace restored',
        ],
        'plan' => [
            'created' => 'Plan created',
            'updated' => 'Plan changed',
            'deleted' => 'Plan deleted',
        ],
        'impersonation' => [
            'started' => 'Started acting as a user',
            'stopped' => 'Stopped acting as a user',
        ],
    ],
];
