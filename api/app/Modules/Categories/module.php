<?php

use App\Modules\Categories\CategoriesServiceProvider;

// Categories, their default sets and tags (WP-103). A core module: always on. README.md says what other modules use.
return [
    'key' => 'categories',
    'core' => true,
    'requires' => ['tenancy'],
    'permissions' => [
        // The keys cover categories and tags. `update` and `delete` reach the member's own ones only.
        'categories.view',
        'categories.create',
        'categories.update',
        'categories.delete',
        // Change and delete everybody's and the default ones, and put them in another order.
        'categories.manage',
    ],
    'providers' => [CategoriesServiceProvider::class],
];
