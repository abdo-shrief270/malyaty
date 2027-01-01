<?php

namespace App\Modules\Notifications\Jobs;

use App\Modules\Kernel\Queue\GoesStale;
use App\Modules\Notifications\Models\PushDevice;
use App\Modules\Notifications\Push\PushMessage;
use App\Modules\Notifications\Push\PushSender;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Str;

/** The try a person asked for from the settings. */
final class SendTestPush implements GoesStale, ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public int $backoff = 5;

    public function __construct(public readonly string $deviceId) {}

    /** Somebody is looking at their screen for it. */
    public static function freshFor(): int
    {
        return 10;
    }

    public function handle(PushSender $sender): void
    {
        $device = PushDevice::query()->live()->find($this->deviceId);
        if ($device === null) {
            return;
        }
        $say = fn (string $key): string => (string) __("notifications::push.{$key}", ['app' => config('app.name')], $device->language);
        $sender->send($device, new PushMessage(Str::lower((string) Str::ulid()), null, $say('test_title'), $say('test_body'), $device->language, null));
    }
}
