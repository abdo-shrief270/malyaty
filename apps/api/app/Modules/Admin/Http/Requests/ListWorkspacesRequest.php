<?php

namespace App\Modules\Admin\Http\Requests;

use App\Modules\Admin\Http\Requests\Concerns\ReadsListQuery;
use App\Modules\Admin\Support\WorkspaceList;
use App\Modules\Tenancy\Models\Workspace;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class ListWorkspacesRequest extends FormRequest
{
    use ReadsListQuery;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'filter' => ['sometimes', 'array'],
            'filter.type' => ['sometimes', Rule::in(Workspace::TYPES)],
            'filter.closed' => ['sometimes', self::flagRule()],
            'filter.plan_id' => ['sometimes', 'string', 'max:26'],
            'filter.owner_id' => ['sometimes', 'string', 'max:26'],
            'filter.member_id' => ['sometimes', 'string', 'max:26'],
            'filter.near_limit' => ['sometimes', self::flagRule()],
            'sort' => ['sometimes', 'string', self::sortRule(WorkspaceList::SORTS)],
        ];
    }

    /**
     * @return array{search: string|null, type: string|null, closed: bool|null, plan_id: string|null, owner_id: string|null, member_id: string|null, near_limit: bool|null, sort: array{0: string, 1: 'asc'|'desc'}|null}
     */
    public function filters(): array
    {
        return [
            'search' => $this->search(),
            'type' => $this->text('type'),
            'closed' => $this->flag('closed'),
            'plan_id' => $this->text('plan_id'),
            'owner_id' => $this->text('owner_id'),
            'member_id' => $this->text('member_id'),
            'near_limit' => $this->flag('near_limit'),
            'sort' => $this->sort(),
        ];
    }
}
