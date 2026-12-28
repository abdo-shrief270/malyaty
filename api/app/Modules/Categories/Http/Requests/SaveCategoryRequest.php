<?php

namespace App\Modules\Categories\Http\Requests;

use App\Modules\Categories\Models\Category;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** For creating and for changing a category. What fits where in the tree is decided by the Actions. */
final class SaveCategoryRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $creating = $this->isMethod('POST');

        return [
            // Real text: no control characters, and nothing that is not UTF-8.
            'name' => [$creating ? 'required' : 'filled', 'bail', 'string', 'max:100', 'regex:/\A\P{Cc}+\z/u'],
            'kind' => [$creating ? 'required_without:parent_id' : 'filled', ...($creating ? ['nullable'] : []), Rule::in(Category::KINDS)],
            'parent_id' => ['sometimes', 'nullable', 'bail', 'string', 'ulid'],
            'icon' => ['sometimes', 'nullable', 'bail', 'string', 'max:50', 'regex:/\A[a-z0-9]+(-[a-z0-9]+)*\z/'],
            'color' => ['sometimes', 'nullable', 'bail', 'string', 'regex:/\A#[0-9A-Fa-f]{6}\z/'],
            'budget_group' => ['sometimes', 'nullable', Rule::in(Category::BUDGET_GROUPS)],
            ...($creating ? [] : ['is_archived' => ['filled', 'boolean']]),
        ];
    }

    /**
     * What the request sent, and nothing it left out.
     *
     * @return array{name?: string, kind?: string, parent_id?: string|null, icon?: string|null, color?: string|null, budget_group?: string|null, is_archived?: bool}
     */
    public function fields(): array
    {
        $data = $this->validated();
        if (isset($data['parent_id'])) {
            $data['parent_id'] = Str::lower($data['parent_id']);
        }
        if (isset($data['color'])) {
            $data['color'] = Str::upper($data['color']);
        }
        if (isset($data['is_archived'])) {
            $data['is_archived'] = $this->boolean('is_archived');
        }

        return $data;
    }
}
