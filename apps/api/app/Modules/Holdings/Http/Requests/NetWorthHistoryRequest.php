<?php

namespace App\Modules\Holdings\Http\Requests;

use App\Modules\Currency\Support\ExchangeRates;
use Illuminate\Foundation\Http\FormRequest;

final class NetWorthHistoryRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(ExchangeRates $rates): array
    {
        return [
            'months' => ['sometimes', 'nullable', 'bail', 'integer', 'between:1,60'],
            'until' => ['sometimes', 'nullable', 'bail', 'string', 'date_format:Y-m-d', 'after_or_equal:'.ExchangeRates::FIRST_DAY, 'before_or_equal:'.$rates->today()],
        ];
    }

    public function months(): int
    {
        return (int) ($this->validated('months') ?? 12);
    }

    public function until(): ?string
    {
        return $this->validated('until');
    }
}
