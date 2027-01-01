<?php

namespace App\Modules\Ai\Http\Controllers;

use App\Modules\Ai\Actions\ChangeAiSettings;
use App\Modules\Ai\Http\Requests\ChangeAiSettingsRequest;
use App\Modules\Ai\Http\Requests\ShowAiMonthRequest;
use App\Modules\Ai\Models\AiSettings;
use App\Modules\Ai\Support\AiBudget;
use App\Modules\Ai\Support\AiConsents;
use App\Modules\Ai\Support\AiGateway;
use App\Modules\Ai\Support\AiReport;
use App\Modules\Auth\Models\User;
use Illuminate\Http\JsonResponse;

/** What Claude costs, for the super-admin panel. */
final class AdminAiController
{
    public function __construct(private readonly AiBudget $budget, private readonly AiReport $report) {}

    public function show(ShowAiMonthRequest $request): JsonResponse
    {
        return new JsonResponse(['data' => [
            'settings' => $this->settings(),
            'is_configured' => AiGateway::isConfigured(),
            ...$this->report->month($request->month()),
        ]]);
    }

    public function user(string $id, AiConsents $consents): JsonResponse
    {
        // As in the users of the panel: suspended ones too, not the row a deleted account leaves behind.
        $user = User::withTrashed()->whereNull('purged_at')->findOrFail($id);

        return new JsonResponse(['data' => [...$this->report->ofUser($user->id), 'has_agreed' => $consents->given($user->id)]]);
    }

    public function update(ChangeAiSettingsRequest $request, ChangeAiSettings $change): JsonResponse
    {
        /** @var User $admin */
        $admin = $request->user();
        $change->handle($admin, $request->settings());

        return new JsonResponse(['data' => $this->settings()]);
    }

    /** @return array{is_enabled: bool, monthly_limit_micros: int|null, is_paused: bool, paused_because: string|null, counted_micros: int|null} */
    private function settings(): array
    {
        $settings = AiSettings::current();
        $because = $this->budget->pausedBecause();

        return [
            'is_enabled' => $settings->is_enabled,
            'monthly_limit_micros' => $settings->monthly_limit_micros,
            'is_paused' => $because !== null,
            'paused_because' => $because,
            'counted_micros' => $this->budget->countedInstead(),
        ];
    }
}
