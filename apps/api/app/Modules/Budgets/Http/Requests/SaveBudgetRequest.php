<?php

namespace App\Modules\Budgets\Http\Requests;

use App\Modules\Budgets\Models\Budget;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Money\MoneyRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** For setting and for changing a budget. What its fields are together is decided by the Action. */
final class SaveBudgetRequest extends FormRequest
{
    /** Shared with the limits that are saved all at once. */
    public const array THRESHOLDS = ['present', 'array', 'list', 'max:5'];

    public const array THRESHOLD = ['bail', 'required', 'integer:strict', 'between:1,200', 'distinct'];

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $isNew = $this->isMethod('POST');
        // Its scope and its period are for good.
        $fixed = fn (mixed ...$rules): array => $isNew ? $rules : ['prohibited'];
        $isTotal = $isNew && $this->input('period') === Budget::TOTAL;
        $day = [$isTotal ? 'required' : 'filled', 'bail', 'string', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:2200-12-31'];

        return [
            'scope_type' => $fixed('required', Rule::in([Budget::CATEGORY, Budget::PROJECT, Budget::COST_CENTER])),
            'scope_id' => $fixed('required', 'bail', 'string', 'ulid'),
            'period' => $fixed('filled', Rule::in($this->input('scope_type') === Budget::CATEGORY ? [Budget::MONTHLY] : [Budget::MONTHLY, Budget::TOTAL])),
            'amount' => [$isNew ? 'required' : 'filled', 'bail', new MoneyRule(allowZero: false)],
            'amount.amount' => ['integer', 'max:'.Budget::MAX_AMOUNT],
            'rollover' => ['filled', 'boolean:strict'],
            'alert_thresholds' => ['sometimes', ...self::THRESHOLDS],
            'alert_thresholds.*' => self::THRESHOLD,
            'starts_on' => $day,
            'ends_on' => $day,
        ];
    }

    /**
     * What the request sent, and nothing it left out.
     *
     * @return array{scope_type?: string, scope_id?: string, period?: string, amount?: Money, rollover?: bool, alert_thresholds?: list<int>, starts_on?: string, ends_on?: string}
     */
    public function fields(): array
    {
        $data = $this->validated();
        if (isset($data['scope_id'])) {
            $data['scope_id'] = Str::lower($data['scope_id']);
        }
        if (isset($data['amount'])) {
            $data['amount'] = Money::fromArray($data['amount']);
        }

        return $data;
    }
}
