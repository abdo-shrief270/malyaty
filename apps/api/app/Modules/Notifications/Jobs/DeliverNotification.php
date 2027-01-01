<?php

namespace App\Modules\Notifications\Jobs;

use App\Modules\Kernel\Concerns\WorkspaceAware;
use App\Modules\Notifications\Models\Notification;
use App\Modules\Notifications\Models\PushDevice;
use App\Modules\Notifications\Support\Days;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** When the time of a notification has come: one message for each device of its member. Running it twice sends once. */
final class DeliverNotification implements ShouldQueue
{
    use Queueable, WorkspaceAware;

    public int $tries = 3;

    public function __construct(public readonly string $notificationId)
    {
        $this->captureWorkspace();
    }

    public function handle(): void
    {
        $moment = Days::nextMoment();
        if ($moment->isFuture()) {
            // The queue was behind and it is night by now.
            $moved = Notification::query()->whereKey($this->notificationId)->where('deliver_at', '<=', now())->update(['deliver_at' => $moment->utc()]);
            if ($moved === 1) {
                self::dispatch($this->notificationId)->delay($moment);
            }

            return;
        }

        // Taken in one statement, so of two jobs one goes on. Before its time nobody gets it.
        $taken = Notification::query()->whereKey($this->notificationId)->where('deliver_at', '<=', now())->update(['deliver_at' => null]);
        $notification = $taken === 1 ? Notification::query()->unread()->find($this->notificationId) : null;
        if ($notification === null) {
            return;
        }
        foreach (PushDevice::query()->live()->where('user_id', $notification->user_id)->orderBy('id')->pluck('id') as $deviceId) {
            SendPush::dispatch($notification->id, $deviceId);
        }
    }
}
