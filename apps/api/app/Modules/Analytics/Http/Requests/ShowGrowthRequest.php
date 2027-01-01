<?php

namespace App\Modules\Analytics\Http\Requests;

use App\Modules\Analytics\Support\Growth;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class ShowGrowthRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'days' => ['sometimes', 'integer', Rule::in(array_keys(Growth::WEEKS))],
            'account_type' => ['sometimes', 'string', Rule::in(array_keys(Growth::PERSONAS))],
        ];
    }

    public function days(): int
    {
        return (int) $this->validated('days', 30);
    }

    public function accountType(): string
    {
        return $this->validated('account_type', 'all');
    }
}
