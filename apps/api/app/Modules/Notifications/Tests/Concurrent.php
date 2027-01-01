<?php

use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Notifications\Actions\MakeReminders;
use App\Modules\Notifications\Actions\QueueMorningMails;
use App\Modules\Notifications\Jobs\DeliverNotification;
use App\Modules\Notifications\Jobs\SendPush;
use App\Modules\Notifications\Jobs\SendSummary;
use App\Modules\Notifications\Models\Notification;
use App\Modules\Tenancy\Models\Workspace;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;

// Run as a process of its own by ConcurrencyTest: does one piece of work and says what it put into the queue.
if (getenv('CONCURRENT_NOTIFICATIONS') !== false && ! function_exists('test')) {
    require __DIR__.'/../../../../vendor/autoload.php';
    $app = require __DIR__.'/../../../../bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    [$database, $workspaceId, $now, $at, $what] = json_decode((string) getenv('CONCURRENT_NOTIFICATIONS'), true);
    config(['database.connections.pgsql' => $database]);
    Queue::fake();
    Carbon::setTestNow($now);

    app(WorkspaceContext::class)->runAs(Workspace::query()->findOrFail($workspaceId), function () use ($what, $at): void {
        $ids = Notification::query()->pluck('id')->all();
        while (microtime(true) < $at) {
            usleep(100);
        }
        match ($what) {
            'remind' => app(MakeReminders::class)->handle(),
            'mail' => app(QueueMorningMails::class)->handle(),
            'deliver' => array_walk($ids, fn (string $id) => (new DeliverNotification($id))->handle()),
        };
    });
    echo json_encode(['deliver' => Queue::pushed(DeliverNotification::class)->count(), 'push' => Queue::pushed(SendPush::class)->count(), 'mail' => Queue::pushed(SendSummary::class)->count()]);
}
