<?php

namespace App\Modules\Tenancy\Http\Requests;

use App\Modules\Tenancy\Models\Workspace;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class UpdateWorkspaceRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'string', 'max:100'],
            'country' => ['sometimes', 'string', 'regex:/^[A-Z]{2}$/'],
            'timezone' => ['sometimes', 'timezone:all'],
            'locale' => ['sometimes', Rule::in(['ar', 'en'])],
            'budget_mode' => ['sometimes', Rule::in(Workspace::BUDGET_MODES)],
            // Fixed at creation: every stored base amount is in it.
            'base_currency' => ['prohibited'],
            'type' => ['prohibited'],
        ];
    }
}
