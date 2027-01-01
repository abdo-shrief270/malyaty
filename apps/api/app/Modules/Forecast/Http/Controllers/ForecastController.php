<?php

namespace App\Modules\Forecast\Http\Controllers;

use App\Modules\Forecast\Actions\SaveForecastSettings;
use App\Modules\Forecast\Http\Requests\SaveForecastSettingsRequest;
use App\Modules\Forecast\Http\Requests\ShowForecastRequest;
use App\Modules\Forecast\Http\Resources\ForecastResource;
use App\Modules\Forecast\Models\ForecastSettings;
use App\Modules\Forecast\Support\Ahead;
use App\Modules\Forecast\Support\Curve;
use App\Modules\Forecast\Support\EverydaySpending;
use App\Modules\Forecast\Support\SafeToSpend;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Http\JsonResponse;

final class ForecastController
{
    public function __construct(private readonly WorkspaceContext $context) {}

    public function safeToSpend(SafeToSpend $safeToSpend): JsonResponse
    {
        $this->authorizeNumbers();

        return new JsonResponse(['data' => $safeToSpend->of()]);
    }

    public function show(ShowForecastRequest $request, Ahead $ahead, EverydaySpending $spending): JsonResponse
    {
        $this->authorizeNumbers();
        $outlook = $ahead->until($ahead->dayIn($request->months()));
        $everyday = $request->withEveryday() ? $spending->of($outlook) : null;

        return new JsonResponse(['data' => ForecastResource::of($outlook, Curve::of($outlook, $outlook->counted(), $everyday['per_day'] ?? 0), $everyday)]);
    }

    public function settings(): JsonResponse
    {
        $this->context->authorize('forecast.view');

        return $this->answer(ForecastSettings::current());
    }

    public function saveSettings(SaveForecastSettingsRequest $request, SaveForecastSettings $save): JsonResponse
    {
        $this->context->authorize('forecast.manage');

        return $this->answer($save->handle($request->settings()));
    }

    /** All of them stand on the balances. */
    private function authorizeNumbers(): void
    {
        $this->context->authorize('forecast.view');
        $this->context->authorize('accounts.view');
    }

    private function answer(ForecastSettings $settings): JsonResponse
    {
        return new JsonResponse(['data' => [...$settings->only(['card_payment', 'with_goals']), 'can' => ['update' => $this->context->can('forecast.manage')]]]);
    }
}
