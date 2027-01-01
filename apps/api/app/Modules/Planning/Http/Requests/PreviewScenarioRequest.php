<?php

namespace App\Modules\Planning\Http\Requests;

use App\Modules\Forecast\Http\Requests\ShowForecastRequest;
use App\Modules\Planning\Models\Scenario;
use Closure;

/**
 * @phpstan-import-type Adjustment from Scenario
 */
final class PreviewScenarioRequest extends ShowForecastRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return ['months' => ['sometimes', 'bail', 'required', 'integer', 'between:1,12'], 'variable' => ['sometimes', 'bail', 'required', 'boolean:strict'], ...AdjustmentRules::for($this->input('adjustments'), 'required')];
    }

    /**
     * @return list<Closure>
     */
    public function after(): array
    {
        return [AdjustmentRules::after(...)];
    }

    /**
     * @return list<Adjustment>
     */
    public function adjustments(): array
    {
        return AdjustmentRules::normal($this->validated('adjustments'));
    }
}
