<?php

namespace App\Modules\Tenancy\Http\Requests;

use App\Modules\Tenancy\Models\WorkspaceMember;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class UpdateMemberRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'role_id' => ['sometimes', 'string', 'max:26'],
            'status' => ['sometimes', Rule::in([WorkspaceMember::ACTIVE, WorkspaceMember::SUSPENDED])],
        ];
    }
}
