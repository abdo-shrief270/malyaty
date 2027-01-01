<?php

use App\Modules\CreditCards\Contributors\StatementsContributor;
use App\Modules\CreditCards\CreditCardsServiceProvider;

// What the bank agreed on for a credit card, its statements, and what is still to pay (WP-301). See README.md.
return [
    'key' => 'credit_cards',
    'requires' => ['tenancy', 'accounts', 'categories', 'transactions', 'scheduled', 'dashboard'],
    'permissions' => [
        'credit_cards.view',
        // The settings and rewards of every shared card. Whoever may change the account may change its card without it.
        'credit_cards.manage',
    ],
    'nav' => [
        ['key' => 'cards', 'route' => '/app/cards', 'icon' => 'credit-card', 'order' => 55, 'permission' => 'credit_cards.view'],
    ],
    'widgets' => [
        ['key' => 'card_due', 'size' => 'sm', 'permission' => 'credit_cards.view'],
    ],
    'auto_enable_on' => ['account.created:type=credit_card'],
    // ForecastContributor is the one thing used of Forecast, which is not in `requires`: cards work without it (docs/04).
    'forecast_contributor' => StatementsContributor::class,
    'providers' => [CreditCardsServiceProvider::class],
];
