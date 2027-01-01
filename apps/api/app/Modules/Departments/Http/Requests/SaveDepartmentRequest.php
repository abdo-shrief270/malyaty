<?php

namespace App\Modules\Departments\Http\Requests;

use App\Modules\Contacts\Http\Requests\SaveContactRequest;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;

/** For adding and for changing a department. */
final class SaveDepartmentRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $isNew = $this->isMethod('POST');

        return [
            'name' => [$isNew ? 'required' : 'filled', 'bail', 'string', 'max:150', SaveContactRequest::LINE],
            'parent_id' => ['sometimes', 'nullable', 'bail', 'string', 'ulid'],
            'is_archived' => $isNew ? ['prohibited'] : ['filled', 'boolean:strict'],
        ];
    }

    /**
     * What the request sent, and nothing it left out.
     *
     * @return array{name?: string, parent_id?: string|null, is_archived?: bool}
     */
    public function fields(): array
    {
        $data = $this->validated();

        return isset($data['parent_id']) ? [...$data, 'parent_id' => Str::lower($data['parent_id'])] : $data;
    }
}
