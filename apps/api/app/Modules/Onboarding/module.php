<?php

use App\Modules\Onboarding\OnboardingServiceProvider;

// The first minute (docs/04-modules-and-onboarding.md §4): a few answers become a workspace with its accounts. It creates
// through the Actions of Tenancy and Accounts, which are always there, and reads currencies of Currency. A platform module
// can only require platform modules, so those two are named here and not below.
return [
    'key' => 'onboarding',
    'system' => true,
    'requires' => ['auth', 'tenancy', 'ai'],
    'providers' => [OnboardingServiceProvider::class],
];
