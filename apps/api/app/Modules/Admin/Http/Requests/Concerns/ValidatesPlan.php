<?php

namespace App\Modules\Admin\Http\Requests\Concerns;

use App\Modules\Admin\Support\PlanCatalog;
use App\Modules\Entitlements\Models\Plan;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * What a plan may be made of, for creating and changing one: modules from the registry, a limit per known metric.
 *
 * @mixin FormRequest
 */
trait ValidatesPlan
{
    /**
     * @return array<string, mixed>
     */
    protected function planRules(): array
    {
        return [
            'is_default' => ['sometimes', 'boolean'],
            'all_modules' => ['sometimes', 'boolean'],
            'modules' => ['sometimes', 'array'],
            'modules.*' => ['string', 'distinct', Rule::in(app(PlanCatalog::class)->switchableModules())],
            'limits' => ['sometimes', 'array'],
            // Whole numbers only: the limit of a metric is a count, never a fraction.
            'limits.*' => ['nullable', 'integer', 'min:0', 'max:'.Plan::HIGHEST_LIMIT],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'key.regex' => __('admin::validation.plan_key_format'),
            'key.unique' => __('admin::validation.plan_key_taken'),
            'key.prohibited' => __('admin::validation.plan_key_fixed'),
            'modules.*.in' => __('admin::validation.module_unknown'),
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $limits = $this->input('limits');
            foreach (array_diff(array_keys(is_array($limits) ? $limits : []), app(PlanCatalog::class)->metricKeys()) as $metric) {
                $validator->errors()->add('limits.'.$metric, __('admin::validation.metric_unknown'));
            }
        });
    }

    /**
     * @return array{key?: string, name?: string, is_default?: bool, all_modules?: bool, modules?: list<string>, limits?: array<string, int|null>}
     */
    public function plan(): array
    {
        $data = [];
        foreach (['key', 'name'] as $field) {
            if ($this->has($field)) {
                $data[$field] = $this->string($field)->toString();
            }
        }
        foreach (['is_default', 'all_modules'] as $field) {
            if ($this->has($field)) {
                $data[$field] = $this->boolean($field);
            }
        }
        if ($this->has('modules')) {
            $data['modules'] = array_values(array_map(strval(...), (array) $this->input('modules')));
        }
        if ($this->has('limits')) {
            $data['limits'] = [];
            foreach ((array) $this->input('limits') as $metric => $limit) {
                $data['limits'][(string) $metric] = $limit === null ? null : (int) $limit;
            }
        }

        return $data;
    }
}
