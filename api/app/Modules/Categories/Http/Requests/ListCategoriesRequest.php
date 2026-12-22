<?php

namespace App\Modules\Categories\Http\Requests;

use App\Modules\Categories\Models\Category;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class ListCategoriesRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'filter' => ['sometimes', 'nullable', 'array'],
            'filter.kind' => ['sometimes', 'nullable', Rule::in(Category::KINDS)],
            'filter.is_archived' => ['sometimes', 'nullable', Rule::in(['true', 'false', '1', '0'])],
        ];
    }

    public function kind(): ?string
    {
        return $this->validated('filter.kind');
    }

    public function isArchived(): ?bool
    {
        $value = $this->validated('filter.is_archived');

        return $value === null ? null : in_array($value, ['true', '1'], true);
    }
}
