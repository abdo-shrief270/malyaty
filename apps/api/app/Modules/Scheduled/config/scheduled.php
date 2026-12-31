<?php

use Illuminate\Support\Env;

// Env::get() is what env() calls; see the configuration of Currency.

return [
    // The hour of the workspace's day in which what is due is recorded. Not midnight: a change to summer time can skip that.
    'hour' => (int) Env::get('SCHEDULED_HOUR', 5),
];
