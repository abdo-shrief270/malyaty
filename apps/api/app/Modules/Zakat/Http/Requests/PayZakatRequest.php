<?php

namespace App\Modules\Zakat\Http\Requests;

use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Money\MoneyRule;
use App\Modules\Transactions\Models\Transaction;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;

final class PayZakatRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'account_id' => ['required', 'bail', 'string', 'ulid'],
            'amount' => ['filled', 'bail', new MoneyRule(allowZero: false)],
            'amount.amount' => ['integer', 'max:'.Transaction::MAX_AMOUNT],
            'occurred_on' => ['filled', 'bail', 'string', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before_or_equal:2200-12-31'],
        ];
    }

    /**
     * @return array{account_id: string, amount?: Money, occurred_on?: string}
     */
    public function payment(): array
    {
        $data = $this->validated();
        $data['account_id'] = Str::lower($data['account_id']);
        if (isset($data['amount'])) {
            $data['amount'] = Money::fromArray($data['amount']);
        }

        return $data;
    }
}
