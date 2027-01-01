<?php

namespace App\Modules\Notifications\Jobs;

use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Concerns\WorkspaceAware;
use App\Modules\Notifications\Models\Notification;
use App\Modules\Notifications\Models\PushDevice;
use App\Modules\Notifications\Push\PushMessage;
use App\Modules\Notifications\Push\PushSender;
use App\Modules\Notifications\Support\Days;
use App\Modules\Notifications\Support\Members;
use App\Modules\Notifications\Support\NotificationTypes;
use App\Modules\Notifications\Support\Preferences;
use App\Modules\Notifications\Support\Telling;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Traits\Localizable;

/**
 * One notification to one device. It carries ids, and asks everything again on each try: whether the member still is one, still
 * sees it and still has to know, and whether the device is still signed in.
 */
final class SendPush implements ShouldQueue
{
    use Localizable, Queueable, WorkspaceAware;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [10, 60, 600, 1800];

    public function __construct(public readonly string $notificationId, public readonly string $deviceId)
    {
        $this->captureWorkspace();
    }

    public function handle(Members $members, Telling $telling, NotificationTypes $types, PushSender $sender): void
    {
        $moment = Days::nextMoment();
        if ($moment->isFuture()) {
            // A later try that fell into the night.
            self::dispatch($this->notificationId, $this->deviceId)->delay($moment);

            return;
        }
        $notification = Notification::query()->unread()->find($this->notificationId);
        $type = $notification === null ? null : $types->find($notification->type);
        if ($notification === null || $type === null) {
            return;
        }
        $device = PushDevice::query()->live()->where('user_id', $notification->user_id)->find($this->deviceId);
        if ($device === null) {
            return;
        }

        $message = $members->actAs($notification->user_id, function (User $user) use ($notification, $type, $device, $telling): ?PushMessage {
            if (! Preferences::of($user->id)->push($type)) {
                return null;
            }

            return $this->withLocale($device->language, function () use ($notification, $user, $telling): ?PushMessage {
                $said = $telling->stillFor($notification, $user);

                return $said === null ? null : new PushMessage($notification->id, $notification->workspace_id, $said->title, $said->pushBody ?? $said->body, app()->getLocale(), $said->target);
            });
        });
        if ($message !== null) {
            $sender->send($device, $message);
        }
    }
}
