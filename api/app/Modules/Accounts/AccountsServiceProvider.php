<?php

namespace App\Modules\Accounts;

use App\Modules\Accounts\Support\AccountUsage;
use Illuminate\Support\ServiceProvider;

final class AccountsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Other modules add to it from their own providers.
        $this->app->singleton(AccountUsage::class);
    }
}
