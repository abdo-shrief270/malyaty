<?php

namespace App\Modules\Holdings\Http\Requests;

use App\Modules\Holdings\Models\Holding;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class ListHoldingsRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'filter' => ['sometimes', 'nullable', 'array'],
            'filter.type' => ['sometimes', 'nullable', Rule::in(Holding::TYPES)],
            'filter.is_archived' => ['sometimes', 'nullable', Rule::in(['true', 'false'])],
        ];
    }

    /**
     * @return Builder<Holding>
     */
    public function holdings(WorkspaceContext $context): Builder
    {
        $type = $this->validated('filter.type');

        return Holding::query()->visibleTo((string) $context->userId())
            ->archived($this->validated('filter.is_archived') === 'true')
            ->when($type !== null, fn (Builder $holdings) => $holdings->where('type', $type));
    }
}
