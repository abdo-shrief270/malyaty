<?php

namespace App\Modules\Budgets\Http\Requests;

use App\Modules\Budgets\Models\Budget;
use App\Modules\Categories\Models\Category;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Money\MoneyRule;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;

final class SaveCategoryLimitsRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // An empty list ends them all.
            'limits' => ['present', 'array', 'list', 'max:'.Category::MAX_PER_WORKSPACE],
            'limits.*.category_id' => ['required', 'bail', 'string', 'ulid', 'distinct:ignore_case'],
            'limits.*.amount' => ['required', 'bail', new MoneyRule(allowZero: false)],
            'limits.*.amount.amount' => ['integer', 'max:'.Budget::MAX_AMOUNT],
            'limits.*.rollover' => ['filled', 'boolean:strict'],
            'limits.*.alert_thresholds' => ['sometimes', 'bail', ...SaveBudgetRequest::THRESHOLDS, function (string $attribute, mixed $value, Closure $fail): void {
                // `distinct` would compare them with those of the other limits.
                if (is_array($value) && array_unique($value, SORT_REGULAR) !== $value) {
                    $fail('validation.distinct')->translate();
                }
            }],
            'limits.*.alert_thresholds.*' => array_diff(SaveBudgetRequest::THRESHOLD, ['distinct']),
        ];
    }

    /**
     * @return array<string, array{amount: Money, rollover?: bool, alert_thresholds?: list<int>}> by category, in the order they were sent
     */
    public function limits(): array
    {
        $limits = [];
        foreach ($this->validated('limits') as $row) {
            $limits[Str::lower($row['category_id'])] = ['amount' => Money::fromArray($row['amount'])] + array_diff_key($row, ['category_id' => 1]);
        }

        return $limits;
    }
}
