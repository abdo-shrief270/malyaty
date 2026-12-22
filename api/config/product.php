<?php

return [

    /*
    | The web app's address. Links in emails (verify, reset, invite) point at it.
    */
    'web_url' => rtrim((string) env('WEB_URL', 'http://localhost:3000'), '/'),

    /*
    | What a new user or workspace starts with until they choose otherwise. The product launches in Egypt.
    */
    'defaults' => [
        'currency' => env('DEFAULT_CURRENCY', 'EGP'),
        'timezone' => env('DEFAULT_TIMEZONE', 'Africa/Cairo'),
        'country' => env('DEFAULT_COUNTRY', 'EG'),
    ],

];
