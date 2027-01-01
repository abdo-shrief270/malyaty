<?php

namespace App\Modules\CostCenters\Http\Requests;

use App\Modules\CostCenters\Models\CostCenter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class ListCostCentersRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'filter' => ['sometimes', 'nullable', 'array'],
            'filter.type' => ['sometimes', 'nullable', Rule::in(CostCenter::TYPES)],
            'filter.is_archived' => ['sometimes', 'nullable', Rule::in(['true', 'false', '1', '0'])],
        ];
    }

    /**
     * @return Builder<CostCenter>
     */
    public function costCenters(): Builder
    {
        $type = $this->validated('filter.type');
        $isArchived = $this->validated('filter.is_archived');

        return CostCenter::query()
            ->when($type !== null, fn (Builder $costCenters) => $costCenters->where('type', $type))
            ->when($isArchived !== null, fn (Builder $costCenters) => $costCenters->where('is_archived', in_array($isArchived, ['true', '1'], true)));
    }
}
