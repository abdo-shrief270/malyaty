<?php

namespace App\Modules\CostCenters\Http\Requests;

use App\Modules\Contacts\Http\Requests\SaveContactRequest;
use App\Modules\CostCenters\Models\CostCenter;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** For adding and for changing a cost center. */
final class SaveCostCenterRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $isNew = $this->isMethod('POST');
        $needed = $isNew ? 'required' : 'filled';

        return [
            'type' => [$needed, 'bail', 'string', Rule::in(CostCenter::TYPES)],
            'name' => [$needed, 'bail', 'string', 'max:150', SaveContactRequest::LINE],
            'plate' => ['sometimes', 'nullable', 'bail', 'string', 'max:30', SaveContactRequest::LINE],
            'model' => ['sometimes', 'nullable', 'bail', 'string', 'max:100', SaveContactRequest::LINE],
            'is_archived' => $isNew ? ['prohibited'] : ['filled', 'boolean:strict'],
        ];
    }
}
