<?php

namespace App\Modules\Notifications\Http\Requests;

use App\Modules\Notifications\Models\PushDevice;
use App\Modules\Notifications\Push\WebPushAddress;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class RegisterPushDeviceRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $rules = [
            'kind' => ['required', 'string', Rule::in([PushDevice::WEB, PushDevice::FCM])],
            'language' => ['required', 'string', Rule::in(['ar', 'en'])],
        ];

        return $this->input('kind') === PushDevice::FCM
            ? [...$rules, 'token' => ['required', 'bail', 'string', 'max:1000', 'regex:/\A[\x21-\x7E]+\z/']]
            : [
                ...$rules,
                'endpoint' => ['required', 'bail', 'string', 'max:1000', function (string $attribute, mixed $value, Closure $fail): void {
                    if (! WebPushAddress::isAllowed((string) $value)) {
                        $fail('notifications::errors.endpoint_not_allowed')->translate();
                    }
                }],
                'keys' => ['required', 'array'],
                'keys.p256dh' => ['required', 'bail', 'string', 'max:200', function (string $attribute, mixed $value, Closure $fail): void {
                    $auth = $this->input('keys.auth');
                    if (is_string($auth) && ! WebPushAddress::areKeys((string) $value, $auth)) {
                        $fail('notifications::errors.keys_not_usable')->translate();
                    }
                }],
                'keys.auth' => ['required', 'string', 'max:100'],
            ];
    }

    /**
     * @return array{kind: string, address: string, keys: array{p256dh: string, auth: string}|null, language: string}
     */
    public function fields(): array
    {
        $fields = $this->validated();

        return [
            'kind' => $fields['kind'],
            'address' => $fields['endpoint'] ?? $fields['token'],
            'keys' => isset($fields['keys']) ? ['p256dh' => $fields['keys']['p256dh'], 'auth' => $fields['keys']['auth']] : null,
            'language' => $fields['language'],
        ];
    }
}
