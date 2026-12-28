<?php

namespace App\Modules\Currency\Http\Requests;

use App\Modules\Currency\Http\Requests\Concerns\ReadsPairAndDay;
use App\Modules\Currency\Support\ExchangeRates;
use Illuminate\Foundation\Http\FormRequest;

final class ListExchangeRatesRequest extends FormRequest
{
    use ReadsPairAndDay;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return ['on' => ['sometimes', 'nullable', ...$this->dayRules()]];
    }

    /** Today in the workspace when it was left out. */
    public function on(): string
    {
        return $this->filled('on') ? $this->string('on')->toString() : app(ExchangeRates::class)->today();
    }
}
