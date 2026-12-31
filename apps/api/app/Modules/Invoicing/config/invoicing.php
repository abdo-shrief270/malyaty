<?php

return [
    // Mails with an invoice. They go to addresses somebody types, so this keeps the app from being used to send others.
    'mails_per_hour' => 10, // for each member
    'mails_per_day' => 30, // for each workspace

    'logo' => [
        'max_bytes' => 1024 * 1024,
        'max_side' => 2000, // pixels
    ],
];
