<?php

namespace App\Modules\Planning\Http\Requests;

use App\Modules\Contacts\Http\Requests\SaveContactRequest;
use App\Modules\Planning\Models\Scenario;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

/**
 * @phpstan-import-type Adjustment from Scenario
 */
final class SaveScenarioRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $needed = $this->isMethod('POST') ? 'required' : 'filled';

        return ['name' => [$needed, 'bail', 'string', 'max:150', SaveContactRequest::LINE], ...AdjustmentRules::for($this->input('adjustments'), $needed)];
    }

    /**
     * @return list<Closure>
     */
    public function after(): array
    {
        return [AdjustmentRules::after(...)];
    }

    /**
     * What the request sent, and nothing it left out.
     *
     * @return array{name?: string, adjustments?: list<Adjustment>}
     */
    public function fields(): array
    {
        $data = $this->validated();
        if (isset($data['adjustments'])) {
            $data['adjustments'] = AdjustmentRules::normal($data['adjustments']);
        }

        return $data;
    }
}
