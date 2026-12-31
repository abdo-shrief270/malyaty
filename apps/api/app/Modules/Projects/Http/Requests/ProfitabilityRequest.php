<?php

namespace App\Modules\Projects\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;

final class ProfitabilityRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'filter' => ['sometimes', 'nullable', 'array'],
            'filter.contact_id' => ['sometimes', 'nullable', 'bail', 'string', 'ulid'],
        ];
    }

    public function contactId(): ?string
    {
        $id = $this->validated('filter.contact_id');

        return $id === null ? null : Str::lower($id);
    }
}
