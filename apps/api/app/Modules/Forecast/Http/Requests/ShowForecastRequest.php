<?php

namespace App\Modules\Forecast\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** How far to look and whether the everyday spending counts: `months` and `variable`. */
class ShowForecastRequest extends FormRequest
{
    public const int DEFAULT_MONTHS = 3;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'months' => ['sometimes', 'bail', 'required', 'integer', 'between:1,12'],
            // As text it comes from an address.
            'variable' => ['sometimes', 'bail', 'required', 'in:0,1,true,false'],
        ];
    }

    public function months(): int
    {
        return (int) $this->validated('months', self::DEFAULT_MONTHS);
    }

    public function withEveryday(): bool
    {
        return filter_var($this->validated('variable', false), FILTER_VALIDATE_BOOL);
    }
}
