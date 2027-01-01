<?php

namespace App\Modules\Holdings\Http\Requests;

use App\Modules\Holdings\Models\Holding;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Money\MoneyRule;
use Illuminate\Foundation\Http\FormRequest;

final class ValueHoldingRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'amount' => ['required', 'bail', new MoneyRule],
            'amount.amount' => ['integer', 'max:'.Holding::MAX_AMOUNT],
            'valued_on' => ['filled', ...SaveHoldingRequest::DAY],
        ];
    }

    public function amount(): Money
    {
        return Money::fromArray($this->validated('amount'));
    }
}
