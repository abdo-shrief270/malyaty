<?php

return [
    // Files of reports.
    'exports' => [
        'per_hour' => 20, // for each member
        'per_day' => 100, // for each workspace
        'hours' => 24, // how long one is kept
        'stuck_minutes' => 5, // one that takes longer has failed
    ],
];
