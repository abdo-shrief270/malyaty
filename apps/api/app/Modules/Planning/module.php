<?php

use App\Modules\Planning\PlanningServiceProvider;

// What a member tries on the forecast, and the plan to pay debts (WP-305). README.md says how.
//
// The debt plan reads the cards of `credit_cards` while that module is on. It is not in `requires`, which would switch it on for everybody who tries something on the
// forecast: a named exception to golden rule 5, as Holdings has it.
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
    // Only the debt plan. What if is a part of the page of the forecast.
    'nav' => [
        ['key' => 'debts', 'route' => '/app/debts', 'icon' => 'flag', 'order' => 58, 'permission' => 'planning.view'],
    ],
    // Told by the forecast: Forecast\Listeners\SwitchOnWithScheduledItem.
    'auto_enable_on' => ['scheduled_item.created'],
    'providers' => [PlanningServiceProvider::class],
];
