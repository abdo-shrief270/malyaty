<?php

namespace App\Modules\Admin\Http\Requests;

use App\Modules\Admin\Http\Requests\Concerns\ReadsListQuery;
use App\Modules\Admin\Support\UserList;
use Illuminate\Foundation\Http\FormRequest;

final class ListUsersRequest extends FormRequest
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
            'filter.suspended' => ['sometimes', self::flagRule()],
            'filter.verified' => ['sometimes', self::flagRule()],
            'filter.super_admin' => ['sometimes', self::flagRule()],
            'filter.two_factor' => ['sometimes', self::flagRule()],
            'sort' => ['sometimes', 'string', self::sortRule(UserList::SORTS)],
        ];
    }

    /**
     * @return array{search: string|null, suspended: bool|null, verified: bool|null, super_admin: bool|null, two_factor: bool|null, sort: array{0: string, 1: 'asc'|'desc'}|null}
     */
    public function filters(): array
    {
        return [
            'search' => $this->search(),
            'suspended' => $this->flag('suspended'),
            'verified' => $this->flag('verified'),
            'super_admin' => $this->flag('super_admin'),
            'two_factor' => $this->flag('two_factor'),
            'sort' => $this->sort(),
        ];
    }
}
