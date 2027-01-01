<?php

use Illuminate\Support\Env;

// Env::get() is what env() calls; see the configuration of Currency.

return [
    // The hour of the workspace's day in which statements are closed. Not midnight: a change to summer time can skip that.
    'hour' => (int) Env::get('CREDIT_CARDS_HOUR', 5),
];
