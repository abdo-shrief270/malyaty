<?php

namespace App\Modules\Admin\Http\Requests;

use App\Modules\Admin\Actions\StartImpersonation;
use App\Modules\Kernel\Support\TypedText;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class StartImpersonationRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // A suspended user exists too: the action says why they cannot be impersonated.
            'user_id' => ['required', 'bail', 'string', 'ulid', Rule::exists('users', 'id')],
            'reason' => ['required', 'bail', 'string', 'min:'.StartImpersonation::REASON_MIN, 'max:'.StartImpersonation::REASON_MAX, TypedText::LINES],
        ];
    }
}
