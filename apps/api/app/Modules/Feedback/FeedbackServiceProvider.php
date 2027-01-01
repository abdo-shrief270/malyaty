<?php

namespace App\Modules\Feedback;

use App\Modules\Admin\Support\PanelSections;
use Illuminate\Support\ServiceProvider;

final class FeedbackServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->app->make(PanelSections::class)->add('feedback', order: 20);
    }
}
