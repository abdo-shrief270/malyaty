<?php

use App\Modules\TimeTracking\TimeTrackingServiceProvider;

// Time worked on projects (WP-204). README.md says how it meets invoicing.
return [
    'key' => 'time_tracking',
    'requires' => ['tenancy', 'contacts', 'projects', 'reports', 'dashboard'],
    'permissions' => [
        // Everybody's time.
        'time_tracking.view',
        'time_tracking.create',
        // Both reach one's own time; `manage` makes that everybody's.
        'time_tracking.update',
        'time_tracking.delete',
        'time_tracking.manage',
    ],
    'nav' => [
        ['key' => 'time', 'route' => '/app/time', 'icon' => 'clock', 'order' => 54, 'permission' => 'time_tracking.view'],
    ],
    'widgets' => [
        // The time of this week, and what of all time is on no invoice yet.
        ['key' => 'time_week', 'size' => 'sm', 'permission' => 'time_tracking.view'],
    ],
    'quick_actions' => ['time.create'],
    'auto_enable_on' => ['project.saved:billing_type=hourly'],
    'providers' => [TimeTrackingServiceProvider::class],
];
