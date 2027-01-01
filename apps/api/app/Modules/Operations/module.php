<?php

use App\Modules\Operations\OperationsServiceProvider;

// The system page of the panel: what waits, what failed, whether each service works and when the timed work last ran. A
// platform module. It reads what the framework and other modules keep (failed jobs, files, exchange rates), and only requires
// others of its kind.
return [
    'key' => 'operations',
    'system' => true,
    'requires' => ['auth', 'admin', 'ai'],
    'providers' => [OperationsServiceProvider::class],
];
