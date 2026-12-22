<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Cross-Origin Resource Sharing (CORS)
    |--------------------------------------------------------------------------
    |
    | The web app (WEB_URL) is the only browser origin of the API. It signs in
    | with Sanctum's cookie, so its requests carry credentials. The mobile app
    | and public API tokens are not browsers and need no entry here.
    |
    */

    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['*'],

    'allowed_origins' => array_values(array_filter([env('WEB_URL', 'http://localhost:3000')])),

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    // `Date`: countdowns in the web app follow the server's clock. The Admin module adds its impersonation headers.
    'exposed_headers' => ['Date'],

    'max_age' => 0,

    'supports_credentials' => true,

];
