<?php

namespace App\Modules\Ai\Http\Controllers;

use App\Modules\Ai\Actions\GiveAiConsent;
use App\Modules\Ai\Actions\WithdrawAiConsent;
use App\Modules\Ai\Models\AiConsent;
use App\Modules\Ai\Support\AiBudget;
use App\Modules\Ai\Support\AiConsents;
use App\Modules\Ai\Support\AiGateway;
use App\Modules\Auth\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class AiConsentController
{
    public function show(Request $request): JsonResponse
    {
        $consent = AiConsent::query()->where('user_id', $this->userId($request))->first();
        $isCurrent = $consent?->version === AiConsents::version();

        return new JsonResponse(['data' => [
            'is_available' => AiGateway::isConfigured(),
            'is_paused' => app(AiBudget::class)->pausedBecause() !== null,
            'has_agreed' => $isCurrent,
            'agreed_before' => $consent !== null && ! $isCurrent,
            'agreed_at' => $isCurrent ? $consent->agreed_at->toIso8601ZuluString() : null,
            'version' => AiConsents::version(),
        ]]);
    }

    public function store(Request $request, GiveAiConsent $give): JsonResponse
    {
        $data = $request->validate(['version' => ['required', 'integer']]);
        $give->handle($this->userId($request), (int) $data['version']);

        return $this->show($request);
    }

    public function destroy(Request $request, WithdrawAiConsent $withdraw): JsonResponse
    {
        $withdraw->handle($this->userId($request));

        return $this->show($request);
    }

    private function userId(Request $request): string
    {
        /** @var User $user */
        $user = $request->user();

        return $user->id;
    }
}
