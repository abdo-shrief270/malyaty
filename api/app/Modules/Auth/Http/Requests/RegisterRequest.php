<?php

namespace App\Modules\Auth\Http\Requests;

use App\Modules\Auth\Rules\NotAGuessablePassword;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

final class RegisterRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('email'))) {
            $this->merge(['email' => mb_strtolower(trim($this->input('email')))]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'string', 'email:rfc', 'max:255', Rule::unique('users', 'email')],
            'password' => ['required', 'string', Password::min(8), 'max:200', new NotAGuessablePassword],
            'phone' => ['sometimes', 'nullable', 'string', 'max:32'],
            'locale' => ['sometimes', 'nullable', Rule::in(['ar', 'en'])],
            'timezone' => ['sometimes', 'nullable', 'timezone:all'],
            'display_currency' => ['sometimes', 'nullable', 'string', 'regex:/^[A-Z]{3}$/'],
            'referral_code' => ['sometimes', 'nullable', 'string', 'max:32'],
            // Sent by a form that asked for consent: the version of the terms and the privacy policy it showed.
            'terms_version' => ['sometimes', 'nullable', 'string', 'max:32'],
            // A mobile app registers and gets its device token in one call.
            'device_name' => ['required_with:platform', 'string', 'max:100'],
            'platform' => ['required_with:device_name', Rule::in(['android', 'ios'])],
            'push_token' => ['sometimes', 'nullable', 'string', 'max:4096'],
        ];
    }
}
