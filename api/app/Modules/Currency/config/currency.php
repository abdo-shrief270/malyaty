<?php

use App\Modules\Currency\Feeds\FrankfurterFeed;
use Illuminate\Support\Env;

// Merged by CurrencyServiceProvider, and part of the cached configuration like the files in /config: nothing else in the
// module reads the environment. Env::get() is what env() calls.

return [

    /*
    | The daily exchange rates. Another source is one more class that implements Feeds\RateFeed, its entry under
    | `feeds`, and CURRENCY_FEED naming it.
    */
    'feed' => Env::get('CURRENCY_FEED', 'frankfurter'),

    'feeds' => [
        // Rates of central banks, free and without a key. It can be self-hosted: point the URL at your own instance.
        'frankfurter' => [
            'adapter' => FrankfurterFeed::class,
            'url' => Env::get('CURRENCY_FRANKFURTER_URL', 'https://api.frankfurter.dev/v2'),
            // Seconds for the whole answer.
            'timeout' => (int) Env::get('CURRENCY_FRANKFURTER_TIMEOUT', 15),
        ],
    ],

    /*
    | When the rates are fetched, daily, in UTC. Most central banks have published by then.
    */
    'fetch_at' => Env::get('CURRENCY_FETCH_AT', '17:00'),

];
