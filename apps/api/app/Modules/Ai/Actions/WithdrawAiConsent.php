<?php

namespace App\Modules\Ai\Actions;

use App\Modules\Ai\Events\AiConsentWithdrawn;
use App\Modules\Ai\Models\AiConsent;
use Illuminate\Support\Facades\DB;

/** Takes the agreement back. What was said until then goes with it: the modules that keep it listen. */
final class WithdrawAiConsent
{
    public function handle(string $userId): void
    {
        DB::transaction(function () use ($userId): void {
            AiConsent::query()->where('user_id', $userId)->delete();
            event(new AiConsentWithdrawn($userId));
        });
    }
}
