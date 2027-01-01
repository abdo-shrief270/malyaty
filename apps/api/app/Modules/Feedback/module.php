<?php

use App\Modules\Feedback\FeedbackServiceProvider;

// What people tell us from inside the app (WP-605, in part): problems, ideas with votes, anything else, and the panel's part
// where they are read, sorted and answered. A platform module: it belongs to a person and not to a workspace.
return [
    'key' => 'feedback',
    'system' => true,
    'requires' => ['auth', 'tenancy', 'admin'],
    'providers' => [FeedbackServiceProvider::class],
];
