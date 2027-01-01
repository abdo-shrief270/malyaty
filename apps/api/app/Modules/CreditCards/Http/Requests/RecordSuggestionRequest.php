<?php

namespace App\Modules\CreditCards\Http\Requests;

use App\Modules\CreditCards\Support\Suggestions;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Money\MoneyRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

final class RecordSuggestionRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'kind' => ['required', 'bail', 'string', Rule::in(array_keys(Suggestions::CATEGORIES))],
            'statement_id' => ['required_unless:kind,'.Suggestions::ANNUAL_FEE, 'nullable', 'bail', 'string', 'ulid'],
            'amount' => ['filled', 'bail', new MoneyRule(allowZero: false)],
            'occurred_on' => ['filled', 'bail', 'string', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before_or_equal:2200-12-31'],
        ];
    }

    public function statementId(): ?string
    {
        $id = $this->validated('statement_id');

        return $id === null ? null : Str::lower($id);
    }

    /**
     * @return array{amount?: Money, occurred_on?: string}
     */
    public function taken(): array
    {
        $data = Arr::only($this->validated(), ['amount', 'occurred_on']);
        if (isset($data['amount'])) {
            $data['amount'] = Money::fromArray($data['amount']);
        }

        return $data;
    }
}
