<?php

namespace App\Modules\Tenancy\Http\Requests;

use App\Modules\Kernel\Tenancy\WorkspaceContext;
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
            // The type is fixed, so only among those of the type.
            'persona' => ['sometimes', Rule::in(Workspace::PERSONAS[app(WorkspaceContext::class)->requireWorkspace()->workspaceType()])],
            'name' => ['sometimes', 'string', 'max:100'],
            'country' => ['sometimes', 'string', StoreWorkspaceRequest::country(...)],
            'timezone' => ['sometimes', 'timezone:all'],
            'locale' => ['sometimes', Rule::in(['ar', 'en'])],
            // Fixed at creation: every stored base amount is in it.
            'base_currency' => ['prohibited'],
            'type' => ['prohibited'],
            // Changed through the budgets module only, which has rules for switching (docs/01-architecture.md §11).
            'budget_mode' => ['prohibited'],
        ];
    }
}
