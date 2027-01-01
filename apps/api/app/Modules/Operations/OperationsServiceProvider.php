<?php

namespace App\Modules\Operations;

use App\Modules\Admin\Support\PanelSections;
use App\Modules\Operations\Actions\CountSentMail;
use App\Modules\Operations\Actions\RecordTimedRun;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

final class OperationsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/config/operations.php', 'operations');
    }

    public function boot(): void
    {
        $this->app->make(PanelSections::class)->add('system', order: 100);

        // Rescued: a number for the panel never costs somebody their mail, or sends it twice, and never stops the timed work.
        Event::listen(fn (MessageSent $event) => rescue(fn () => $this->app->make(CountSentMail::class)->handle(count($event->sent->getEnvelope()->getRecipients()))));
        Event::listen(fn (ScheduledTaskFinished $event) => rescue(fn () => $this->app->make(RecordTimedRun::class)->handle($event->task, failed: false)));
        Event::listen(fn (ScheduledTaskFailed $event) => rescue(fn () => $this->app->make(RecordTimedRun::class)->handle($event->task, failed: true)));
    }
}
