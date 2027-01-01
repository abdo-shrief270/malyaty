<?php

namespace App\Modules\Forecast\Http\Requests;

use App\Modules\Forecast\Models\ForecastSettings;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class SaveForecastSettingsRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'card_payment' => ['required', 'bail', 'string', Rule::in([ForecastSettings::FULL, ForecastSettings::MINIMUM])],
            'with_goals' => ['required', 'bail', 'boolean:strict'],
        ];
    }

    /**
     * @return array{card_payment: string, with_goals: bool}
     */
    public function settings(): array
    {
        return ['card_payment' => (string) $this->validated('card_payment'), 'with_goals' => (bool) $this->validated('with_goals')];
    }
}
