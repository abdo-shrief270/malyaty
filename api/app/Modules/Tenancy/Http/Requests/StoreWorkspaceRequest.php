<?php

namespace App\Modules\Tenancy\Http\Requests;

use App\Modules\Kernel\Support\IsoCodes;
use App\Modules\Tenancy\Models\Workspace;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class StoreWorkspaceRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $type = $this->input('type');

        return [
            'type' => ['required', Rule::in(Workspace::TYPES)],
            // Of its type. Without one the workspace gets the first of the type.
            'persona' => ['sometimes', 'nullable', Rule::in(is_string($type) ? Workspace::PERSONAS[$type] ?? [] : [])],
            'name' => ['required', 'string', 'max:100'],
            // Real codes only: the base currency cannot be changed later.
            'base_currency' => ['sometimes', 'nullable', 'string', self::currency(...)],
            'country' => ['sometimes', 'nullable', 'string', self::country(...)],
            'timezone' => ['sometimes', 'nullable', 'timezone:all'],
            'locale' => ['sometimes', 'nullable', Rule::in(['ar', 'en'])],
        ];
    }

    public static function currency(string $attribute, mixed $value, Closure $fail): void
    {
        if (! IsoCodes::isCurrency($value)) {
            $fail(__('tenancy::errors.currency_unknown'));
        }
    }

    public static function country(string $attribute, mixed $value, Closure $fail): void
    {
        if (! IsoCodes::isCountry($value)) {
            $fail(__('tenancy::errors.country_unknown'));
        }
    }
}
