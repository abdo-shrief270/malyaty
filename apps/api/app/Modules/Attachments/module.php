<?php

use App\Modules\Attachments\AttachmentsServiceProvider;

// Files on the records of other modules (WP-105). Always on: other modules build on it, see README.md.
return [
    'key' => 'attachments',
    'core' => true,
    'requires' => ['tenancy', 'notifications'],
    'permissions' => [
        // Open the files of the records one may see.
        'attachments.view',
        // Add files to the records one may change.
        'attachments.create',
        // Delete files of the records one may change.
        'attachments.delete',
    ],
    'providers' => [AttachmentsServiceProvider::class],
];
