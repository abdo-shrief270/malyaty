<?php

use App\Modules\Notifications\NotificationsServiceProvider;

// What a member is told about, in the app, by push and by email (WP-603). Always on, without a permission: each kind of
// notification asks for that of its own subject. It knows no other feature; README.md says how one adds its kinds.
//
// It also reads Reports (the summaries by email) and Currency's Currencies. They are not in `requires`: Reports requires the
// modules that require this one.
return [
    'key' => 'notifications',
    'core' => true,
    'requires' => ['tenancy'],
    'providers' => [NotificationsServiceProvider::class],
];
