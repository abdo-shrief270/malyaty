<?php

namespace App\Modules\Budgets\Http\Requests;

use App\Modules\Budgets\Support\HeldMode;
use App\Modules\Categories\Models\Category;
use App\Modules\Tenancy\Models\Workspace;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

final class SetBudgetModeRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $hasTargets = $this->input('mode') === HeldMode::PERCENTAGE;

        return [
            'mode' => ['required', Rule::in(Workspace::BUDGET_MODES)],
            'targets' => $hasTargets ? ['required', 'array:'.implode(',', Category::BUDGET_GROUPS)] : ['prohibited'],
            ...$hasTargets ? array_fill_keys(array_map(fn (string $group): string => "targets.{$group}", Category::BUDGET_GROUPS), ['required', 'integer:strict', 'between:0,100']) : [],
        ];
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isEmpty() && is_array($this->input('targets')) && array_sum($this->input('targets')) !== 100) {
                $validator->errors()->add('targets', (string) __('budgets::errors.targets_not_100'));
            }
        }];
    }

    /**
     * @return array<string, int>|null
     */
    public function targets(): ?array
    {
        return $this->validated('targets');
    }
}
