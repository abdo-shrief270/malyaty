<?php

namespace App\Modules\Ai\Actions;

use App\Modules\Ai\Models\AiConsent;
use App\Modules\Ai\Support\AiConsents;
use App\Modules\Kernel\Http\Errors\ApiException;

/** The user agrees. It belongs to the user and not to a workspace, so the row itself is the record of it. */
final class GiveAiConsent
{
    /** @param  int  $version  of the text they saw */
    public function handle(string $userId, int $version): void
    {
        if ($version !== AiConsents::version()) {
            throw ApiException::conflict('ai_consent_outdated', (string) __('ai::errors.ai_consent_outdated'), ['version' => AiConsents::version()]);
        }

        // The day of the first yes to this version stays.
        if (! AiConsent::query()->where('user_id', $userId)->where('version', $version)->exists()) {
            AiConsent::query()->updateOrCreate(['user_id' => $userId], ['version' => $version, 'agreed_at' => now()]);
        }
    }
}
