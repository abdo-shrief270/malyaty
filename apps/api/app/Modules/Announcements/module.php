<?php

use App\Modules\Announcements\AnnouncementsServiceProvider;

// A line at the top of the app, for news or planned work, and the panel's part where it is written. A platform module: it is
// for people and not for a workspace.
return [
    'key' => 'announcements',
    'system' => true,
    'requires' => ['auth', 'tenancy', 'admin'],
    'providers' => [AnnouncementsServiceProvider::class],
];
