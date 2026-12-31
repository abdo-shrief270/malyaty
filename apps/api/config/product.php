<?php

return [

    /*
    | The web app's address. Links in emails (verify, reset, invite) point at it.
    */
    'web_url' => rtrim((string) env('WEB_URL', 'http://localhost:3000'), '/'),

    /*
    | The language the web app serves without a prefix; the others live under `/<locale>` (`i18n.defaultLocale` in
    | apps/web/nuxt.config.ts). Links in emails follow it (Kernel\Support\WebLink).
    */
    'web_default_locale' => env('WEB_DEFAULT_LOCALE', 'ar'),

    /*
    | What a new user or workspace starts with until they choose otherwise. The product launches in Egypt.
    */
    'defaults' => [
        'currency' => env('DEFAULT_CURRENCY', 'EGP'),
        'timezone' => env('DEFAULT_TIMEZONE', 'Africa/Cairo'),
        'country' => env('DEFAULT_COUNTRY', 'EG'),
    ],

    /*
    | How many days a closed workspace and a deleted account can still be brought back. After that `account:purge` removes
    | them for good. The privacy policy and the emails name the number.
    */
    'deletion_days' => 30,

    /*
    | How many requests one user, or one address without a sign-in, may send in a minute. Opening a page sends about ten.
    */
    'requests_per_minute' => (int) env('API_REQUESTS_PER_MINUTE', 300),

];
