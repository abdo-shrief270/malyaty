<?php

// A module that exists only for the Kernel's own tests. It is not under app/Modules/*, so the application never
// loads it; the tests load it by hand.
return [
    'key' => 'kernel_notes',
    'requires' => [],
    'workspace_types' => ['personal', 'business'],
    'core' => false,
    'permissions' => ['kernel_notes.view', 'kernel_notes.create', 'kernel_notes.manage'],
    'owner_only_permissions' => ['kernel_notes.manage'],
    'nav' => [
        ['key' => 'notes', 'route' => '/app/notes', 'icon' => 'note', 'order' => 10, 'permission' => 'kernel_notes.view'],
    ],
    'widgets' => [
        ['key' => 'notes_count', 'size' => 'sm', 'permission' => 'kernel_notes.view'],
    ],
    'quick_actions' => ['note.create'],
    'fields' => ['transaction.note'],
];
