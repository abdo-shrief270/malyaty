<?php

use App\Modules\Planning\PlanningServiceProvider;

// What a member tries on the forecast (WP-305, the first half). README.md says how. The plan to pay debts comes here later.
return [
    'key' => 'planning',
    'requires' => ['tenancy', 'forecast'],
    'permissions' => [
        'planning.view',
        // Each for the member's own scenarios. Nobody reaches those of somebody else.
        'planning.create',
        'planning.update',
        'planning.delete',
    ],
    // No entry in the navigation: it is a part of the page of the forecast.
    // Told by the forecast: Forecast\Listeners\SwitchOnWithScheduledItem.
    'auto_enable_on' => ['scheduled_item.created'],
    'providers' => [PlanningServiceProvider::class],
];
