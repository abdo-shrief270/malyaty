<?php

namespace App\Modules\Goals\Http\Requests;

use App\Modules\Contacts\Http\Requests\SaveContactRequest;
use App\Modules\Goals\Models\Goal;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Money\MoneyRule;
use Illuminate\Foundation\Http\FormRequest;

final class AddContributionRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'amount' => ['required', 'bail', new MoneyRule(allowZero: false)],
            'amount.amount' => ['integer', 'max:'.Goal::MAX_AMOUNT],
            'contributed_on' => ['filled', ...SaveGoalRequest::DAY],
            'note' => ['sometimes', 'nullable', 'bail', 'string', 'max:200', SaveContactRequest::LINE],
            'transaction_id' => ['sometimes', 'nullable', 'bail', 'string', 'ulid'],
        ];
    }

    /**
     * @return array{amount: Money, contributed_on?: string, note?: string|null, transaction_id?: string|null}
     */
    public function contribution(): array
    {
        $data = $this->validated();
        $data['amount'] = Money::fromArray($data['amount']);

        return $data;
    }
}
