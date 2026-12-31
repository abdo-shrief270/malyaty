<?php

namespace App\Modules\Ai\Actions;

use App\Modules\Ai\Models\AiConsent;

/**
 * Takes the agreement back. What was said until then goes with it, in every workspace: a table that keeps it has a foreign
 * key to `ai_consents (user_id)` with `cascadeOnDelete()`.
 */
final class WithdrawAiConsent
{
    public function handle(string $userId): void
    {
        AiConsent::query()->where('user_id', $userId)->delete();
    }
}
