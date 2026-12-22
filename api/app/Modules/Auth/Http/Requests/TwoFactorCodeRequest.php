<?php

namespace App\Modules\Auth\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** An authenticator code or a recovery code. With `challenge`, the answer to a sign-in that is waiting for it. */
final class TwoFactorCodeRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'challenge' => ['sometimes', 'nullable', 'string', 'max:128'],
            'code' => ['required_without:recovery_code', 'nullable', 'string', 'max:12'],
            'recovery_code' => ['required_without:code', 'nullable', 'string', 'max:32'],
        ];
    }

    public function code(): ?string
    {
        $code = $this->input('code');

        return is_string($code) ? preg_replace('/\s+/', '', $code) : null;
    }

    public function recoveryCode(): ?string
    {
        $code = $this->input('recovery_code');

        return is_string($code) ? $code : null;
    }
}
