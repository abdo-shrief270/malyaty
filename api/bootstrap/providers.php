<?php

use App\Modules\Kernel\KernelServiceProvider;
use App\Providers\AppServiceProvider;
use App\Providers\HorizonServiceProvider;

return [
    AppServiceProvider::class,
    HorizonServiceProvider::class,
    KernelServiceProvider::class,
];
