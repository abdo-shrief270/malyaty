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
            'note_changed' => 'Support note changed',
        ],
        'workspace' => [
            'plan_changed' => 'Plan changed',
            'module_enabled' => 'Feature switched on',
            'module_disabled' => 'Feature switched off',
            'closed' => 'Workspace closed',
            'restored' => 'Workspace restored',
            'allowance_given' => 'Workspace given more than its plan',
            'allowance_removed' => 'Extra allowance taken back',
        ],
        'plan' => [
            'created' => 'Plan created',
            'updated' => 'Plan edited',
            'deleted' => 'Plan deleted',
        ],
        'impersonation' => [
            'started' => 'Started acting as a user',
            'stopped' => 'Stopped acting as a user',
        ],
        'module' => [
            'paused' => 'Feature paused for everyone',
            'resumed' => 'Feature turned back on',
        ],
        'feedback' => [
            'updated' => 'Message from a user changed',
            'answered' => 'Message from a user answered',
        ],
        'ai' => [
            'settings_changed' => 'Claude settings changed',
        ],
        'announcement' => [
            'created' => 'Announcement created',
            'updated' => 'Announcement changed',
            'deleted' => 'Announcement deleted',
        ],
        'system' => [
            'task_retried' => 'Failed task tried again',
            'task_removed' => 'Failed task removed',
        ],
    ],
];
