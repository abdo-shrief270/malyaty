<?php

namespace App\Modules\Holdings\Http\Requests;

use App\Modules\Currency\Support\ExchangeRates;
use Illuminate\Foundation\Http\FormRequest;

final class MetalPricesRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(ExchangeRates $rates): array
    {
        return [
            'on' => ['sometimes', 'nullable', 'bail', 'string', 'date_format:Y-m-d', 'after_or_equal:'.ExchangeRates::FIRST_DAY, 'before_or_equal:'.$rates->today()],
            'grams' => ['sometimes', 'nullable', ...SaveHoldingRequest::GRAMS],
        ];
    }

    public function day(ExchangeRates $rates): string
    {
        return $this->validated('on') ?? $rates->today();
    }

    /** @return numeric-string|null */
    public function grams(): ?string
    {
        return $this->validated('grams');
    }
}
