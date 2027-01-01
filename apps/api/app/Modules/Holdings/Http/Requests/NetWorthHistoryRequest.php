<?php

namespace App\Modules\Holdings\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class NetWorthHistoryRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return ['months' => ['sometimes', 'nullable', 'bail', 'integer', 'between:1,60']];
    }

    public function months(): int
    {
        return (int) ($this->validated('months') ?? 12);
    }
}
