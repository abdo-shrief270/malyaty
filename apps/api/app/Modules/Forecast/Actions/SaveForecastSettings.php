<?php

namespace App\Modules\Forecast\Actions;

use App\Modules\Forecast\Models\ForecastSettings;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Support\Facades\DB;

final class SaveForecastSettings
{
    public function __construct(private readonly WorkspaceContext $context, private readonly ActivityLogger $activity) {}

    /**
     * @param  array{card_payment: string, with_goals: bool}  $data
     */
    public function handle(array $data): ForecastSettings
    {
        return DB::transaction(function () use ($data): ForecastSettings {
            // Two who save for the first time at once both find the row that one of them made.
            ForecastSettings::query()->toBase()->insertOrIgnore(['id' => (new ForecastSettings)->newUniqueId(), 'workspace_id' => $this->context->requireId(), 'created_at' => now(), 'updated_at' => now()]);
            $settings = ForecastSettings::query()->lockForUpdate()->firstOrFail()->fill($data);
            if ($settings->isDirty()) {
                $this->activity->record('forecast_settings.updated', $settings, ActivityLogger::changes($settings));
                $settings->save();
            }

            return $settings;
        });
    }
}
