<?php

namespace App\Modules\Tenancy\Http\Requests;

use App\Modules\Tenancy\Models\Workspace;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class StoreWorkspaceRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'type' => ['required', Rule::in(Workspace::TYPES)],
            'name' => ['required', 'string', 'max:100'],
            'base_currency' => ['sometimes', 'nullable', 'string', 'regex:/^[A-Z]{3}$/'],
            'country' => ['sometimes', 'nullable', 'string', 'regex:/^[A-Z]{2}$/'],
            'timezone' => ['sometimes', 'nullable', 'timezone:all'],
            'locale' => ['sometimes', 'nullable', Rule::in(['ar', 'en'])],
        ];
    }
}
