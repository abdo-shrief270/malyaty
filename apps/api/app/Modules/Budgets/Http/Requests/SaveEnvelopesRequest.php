<?php

namespace App\Modules\Budgets\Http\Requests;

use App\Modules\Budgets\Models\Budget;
use App\Modules\Categories\Models\Category;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Money\MoneyRule;
use Illuminate\Support\Str;

final class SaveEnvelopesRequest extends MonthRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'envelopes' => ['required', 'array', 'list', 'max:'.Category::MAX_PER_WORKSPACE],
            'envelopes.*.category_id' => ['required', 'bail', 'string', 'ulid', 'distinct:ignore_case'],
            'envelopes.*.amount' => ['present', 'nullable', 'bail', new MoneyRule],
            'envelopes.*.amount.amount' => ['integer', 'max:'.Budget::MAX_AMOUNT],
            'envelopes.*.rollover' => ['filled', 'boolean:strict'],
        ];
    }

    /**
     * @return array<string, array{amount: Money|null, rollover?: bool}> by category, in the order they were sent
     */
    public function envelopes(): array
    {
        $envelopes = [];
        foreach ($this->validated('envelopes') as $row) {
            $envelopes[Str::lower($row['category_id'])] = ['amount' => $row['amount'] === null ? null : Money::fromArray($row['amount'])] + array_intersect_key($row, ['rollover' => 1]);
        }

        return $envelopes;
    }
}
