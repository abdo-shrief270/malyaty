<?php

namespace App\Modules\Announcements;

use App\Modules\Admin\Support\PanelSections;
use Illuminate\Support\ServiceProvider;

final class AnnouncementsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->app->make(PanelSections::class)->add('announcements', order: 90);
    }
}
