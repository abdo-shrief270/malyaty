<?php

// Merged by AttachmentsServiceProvider::register(), so `config:cache` keeps these values as it does those of
// config/*.php. The analyser only knows that folder.

return [
    // A private disk of config/filesystems.php. Files stay on the disk they were stored on (`attachments.disk`), so
    // this can change without moving them. Files leave through this module's own signed route, never by a disk URL.
    'disk' => env('ATTACHMENTS_DISK', 'local'), // @phpstan-ignore larastan.noEnvCallsOutsideOfConfig

    // The folder on that disk; below it, one folder per workspace.
    'directory' => 'attachments',

    // The largest file. Keep it below upload_max_filesize (apps/api/docker/php.prod.ini) and the edge server's limit.
    'max_bytes' => (int) env('ATTACHMENTS_MAX_BYTES', 10 * 1024 * 1024), // @phpstan-ignore larastan.noEnvCallsOutsideOfConfig

    // How many files one user may upload in a minute, over all their workspaces. Enough for a batch of receipts; it keeps
    // one account from tying up the disk. Also said in /packages/contracts/openapi/attachments.yaml.
    'uploads_per_minute' => 30,

    // How long a download link works. Also said in /packages/contracts/openapi/attachments.yaml.
    'link_minutes' => (int) env('ATTACHMENTS_LINK_MINUTES', 5), // @phpstan-ignore larastan.noEnvCallsOutsideOfConfig

    // How many days before `expires_on` the reminder is raised, and from which hour of the workspace's day.
    'reminder_days' => (int) env('ATTACHMENTS_REMINDER_DAYS', 14), // @phpstan-ignore larastan.noEnvCallsOutsideOfConfig
    'reminder_hour' => 8,
];
