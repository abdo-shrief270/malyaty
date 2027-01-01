<?php

use App\Modules\AccountData\AccountDataServiceProvider;

// A person's rights over their own data: a copy of it, and deleting the account (WP-606). A platform module: always on,
// never listed as a feature. It stands on top of every module that keeps data; README.md says what a new one has to do.
// It uses the classes and tables of the core modules too, which are always on; a platform module only requires others of its kind.
return [
    'key' => 'account_data',
    'system' => true,
    'requires' => ['auth', 'admin', 'tenancy', 'entitlements', 'feedback'],
    'providers' => [AccountDataServiceProvider::class],
];
