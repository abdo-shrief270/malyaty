<?php

use App\Modules\Calendar\CalendarServiceProvider;

// What is to come and what was recorded, by day, and feeds for the calendar of a phone (WP-303). README.md says how.
//
// What is to come is what the forecast counts, so this reads Support\Ahead of Forecast, also while that module is off. It is not in `requires`, because
// that would switch the calendar off together with it: a named exception to golden rule 5.
return [
    'key' => 'calendar',
    'requires' => ['tenancy', 'accounts', 'categories', 'contacts', 'transactions', 'reports', 'scheduled'],
    'permissions' => [
        // With it one reads the calendar and one's own feeds, and takes such a feed back.
        'calendar.view',
        'calendar.create',
        'calendar.update',
    ],
    'nav' => [
        ['key' => 'calendar', 'route' => '/app/calendar', 'icon' => 'calendar-days', 'order' => 35, 'permission' => 'calendar.view'],
    ],
    // Told by the forecast: Forecast\Listeners\SwitchOnWithScheduledItem.
    'auto_enable_on' => ['scheduled_item.created'],
    'providers' => [CalendarServiceProvider::class],
];
