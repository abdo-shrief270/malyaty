<?php

namespace App\Modules\Categories;

use App\Modules\Categories\Console\SeedDefaultCategoriesCommand;
use App\Modules\Categories\Listeners\AddDefaultCategories;
use App\Modules\Categories\Support\CategoryUsage;
use App\Modules\Categories\Support\SystemCategories;
use App\Modules\Tenancy\Events\WorkspaceCreated;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

final class CategoriesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Other modules add to both from their own providers.
        $this->app->singleton(CategoryUsage::class);
        $this->app->singleton(SystemCategories::class);
    }

    public function boot(): void
    {
        Event::listen(WorkspaceCreated::class, AddDefaultCategories::class);

        if ($this->app->runningInConsole()) {
            $this->commands([SeedDefaultCategoriesCommand::class]);
        }
    }
}
