<?php

use App\Modules\Zakat\ZakatServiceProvider;

// Each member's own zakat: an estimate of what is due, and what was paid of it (WP-306). See README.md.
return [
    'key' => 'zakat',
    'requires' => ['holdings'],
    'permissions' => [
        // One's own, always: nobody reads somebody else's.
        'zakat.view',
        // To say how it is worked out, keep the zakat of a year and record that it was paid.
        'zakat.create',
    ],
    'nav' => [
        ['key' => 'zakat', 'route' => '/app/zakat', 'icon' => 'heart-handshake', 'order' => 59, 'permission' => 'zakat.view'],
    ],
    'providers' => [ZakatServiceProvider::class],
];
