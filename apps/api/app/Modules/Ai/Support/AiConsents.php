<?php

namespace App\Modules\Ai\Support;

use App\Modules\Ai\Models\AiConsent;
use App\Modules\Kernel\Http\Errors\ApiException;

/** Whether a user agreed that what they write, and the data an answer needs, is sent to Anthropic. */
final class AiConsents
{
    public function given(string $userId): bool
    {
        return AiConsent::query()->where('user_id', $userId)->where('version', self::version())->exists();
    }

    /** Before anything of a user goes out. */
    public function ensure(string $userId): void
    {
        if (! AiGateway::isConfigured()) {
            throw (new AiFailed(AiFailed::UNAVAILABLE))->toApi();
        }
        if (! $this->given($userId)) {
            throw ApiException::forbidden('ai_consent_required', (string) __('ai::errors.ai_consent_required'), ['version' => self::version()]);
        }
    }

    public static function version(): int
    {
        return (int) config('ai.consent_version');
    }
}
