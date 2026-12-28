<?php

namespace App\Modules\Auth\Http\Requests;

use App\Modules\Auth\Rules\NotAGuessablePassword;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

final class UpdateProfileRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'string', 'max:100'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:32'],
            'locale' => ['sometimes', Rule::in(['ar', 'en'])],
            'display_currency' => ['sometimes', 'string', 'regex:/^[A-Z]{3}$/'],
            'timezone' => ['sometimes', 'timezone:all'],
            'password' => ['sometimes', 'string', Password::min(8), 'max:200', new NotAGuessablePassword],
            'current_password' => ['required_with:password', 'string', 'current_password:sanctum'],
        ];
    }
}
