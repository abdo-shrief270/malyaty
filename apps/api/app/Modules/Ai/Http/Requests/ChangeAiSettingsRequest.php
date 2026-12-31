<?php

namespace App\Modules\Ai\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class ChangeAiSettingsRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'is_enabled' => ['sometimes', 'boolean'],
            // One dollar to ten thousand.
            'monthly_limit_micros' => ['sometimes', 'nullable', 'integer', 'min:1000000', 'max:10000000000'],
        ];
    }

    /** @return array{is_enabled?: bool, monthly_limit_micros?: int|null} */
    public function settings(): array
    {
        return [
            ...($this->has('is_enabled') ? ['is_enabled' => $this->boolean('is_enabled')] : []),
            ...($this->has('monthly_limit_micros') ? ['monthly_limit_micros' => $this->input('monthly_limit_micros') === null ? null : $this->integer('monthly_limit_micros')] : []),
        ];
    }
}
