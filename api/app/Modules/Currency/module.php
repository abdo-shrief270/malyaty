<?php

use App\Modules\Currency\CurrencyServiceProvider;

// Currencies, the daily rate feed and the workspace's own rates (WP-101). A feature that can be switched off; what it
// calculates with (Support\ExchangeRates, Support\Currencies) keeps working then, because old foreign transactions
// still have to be read.
return [
    'key' => 'multi_currency',
    'permissions' => [
        // See the rates of a day.
        'multi_currency.view',
        // Set and remove the workspace's own rates.
        'multi_currency.manage',
    ],
    // Declared here only: what reacts to an account being created comes with a later package.
    'auto_enable_on' => ['account.created:currency=foreign'],
    'providers' => [CurrencyServiceProvider::class],
];
