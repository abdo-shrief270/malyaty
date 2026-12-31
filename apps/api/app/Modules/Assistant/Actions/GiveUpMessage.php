<?php

namespace App\Modules\Assistant\Actions;

use App\Modules\Assistant\Models\Message;
use App\Modules\Kernel\Entitlements\Quota;
use Illuminate\Support\Facades\DB;

/** No answer came. The credit goes back, once. */
final class GiveUpMessage
{
    public function __construct(private readonly Quota $quota) {}

    /** @param  string  $reason  one of AiFailed */
    public function handle(string $messageId, string $reason): void
    {
        DB::transaction(function () use ($messageId, $reason): void {
            $given = Message::query()->whereKey($messageId)->where('status', Message::THINKING)->update(['status' => Message::FAILED, 'error' => $reason]);
            if ($given === 1) {
                $this->quota->release('ai_credits');
            }
        });
    }
}
