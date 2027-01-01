<?php

namespace App\Modules\Departments\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class ListDepartmentsRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'filter' => ['sometimes', 'nullable', 'array'],
            'filter.is_archived' => ['sometimes', 'nullable', Rule::in(['true', 'false', '1', '0'])],
        ];
    }

    /** Null for both. */
    public function isArchived(): ?bool
    {
        $wanted = $this->validated('filter.is_archived');

        return $wanted === null ? null : in_array($wanted, ['true', '1'], true);
    }
}
