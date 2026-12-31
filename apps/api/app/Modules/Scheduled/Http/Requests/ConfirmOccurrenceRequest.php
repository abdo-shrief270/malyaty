<?php

namespace App\Modules\Scheduled\Http\Requests;

use App\Modules\Currency\Rules\KnownCurrency;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Money\MoneyRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;

final class ConfirmOccurrenceRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'amount' => ['filled', 'bail', new MoneyRule(allowZero: false)],
            'amount.currency' => ['bail', 'string', new KnownCurrency],
            'occurred_on' => ['filled', 'bail', 'string', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before_or_equal:2200-12-31'],
            'account_id' => ['filled', 'bail', 'string', 'ulid'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function fields(): array
    {
        $data = $this->validated();
        if (isset($data['amount'])) {
            $data['amount'] = Money::fromArray($data['amount']);
        }
        if (isset($data['account_id'])) {
            $data['account_id'] = Str::lower($data['account_id']);
        }

        return $data;
    }
}
