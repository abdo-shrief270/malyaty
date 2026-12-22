<?php

namespace App\Modules\Contacts\Http\Requests;

use App\Modules\Contacts\Models\Contact;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class ListContactsRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'filter' => ['sometimes', 'nullable', 'array'],
            'filter.search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'filter.role' => ['sometimes', 'nullable', Rule::in(Contact::ROLES)],
            'filter.is_archived' => ['sometimes', 'nullable', Rule::in(['true', 'false', '1', '0'])],
        ];
    }

    public function search(): ?string
    {
        return $this->validated('filter.search');
    }

    public function role(): ?string
    {
        return $this->validated('filter.role');
    }

    public function isArchived(): ?bool
    {
        $value = $this->validated('filter.is_archived');

        return $value === null ? null : in_array($value, ['true', '1'], true);
    }
}
