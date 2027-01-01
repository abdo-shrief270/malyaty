<?php

namespace App\Modules\Planning\Http\Requests;

use App\Modules\Planning\Debts\DebtPlan;
use App\Modules\Transactions\Models\Transaction;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ShowDebtPlanRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'method' => ['sometimes', 'bail', 'required', 'string', Rule::in(DebtPlan::METHODS)],
            'extra' => ['sometimes', 'bail', 'required', 'integer', 'between:0,'.Transaction::MAX_AMOUNT],
        ];
    }
}
