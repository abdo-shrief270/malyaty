<?php

use Illuminate\Support\Env;

// Env::get() is what env() calls; see the configuration of Currency.

return [
    // The hour of the workspace's day in which reminders that became due are announced.
    'hour' => (int) Env::get('COST_CENTERS_HOUR', 8),
];
