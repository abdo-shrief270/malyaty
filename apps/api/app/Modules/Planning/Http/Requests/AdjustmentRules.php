<?php

namespace App\Modules\Planning\Http\Requests;

use App\Modules\Accounts\Support\AccountRules;
use App\Modules\Contacts\Http\Requests\SaveContactRequest;
use App\Modules\Currency\Rules\KnownCurrency;
use App\Modules\Kernel\Money\MoneyRule;
use App\Modules\Planning\Models\Scenario;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * `ScenarioAdjustments` in the contract, for the request that keeps them and the one that only tries them.
 *
 * @phpstan-import-type Adjustment from Scenario
 */
final class AdjustmentRules
{
    /** The fields of each type, in the order in which they are kept and answered. */
    private const array FIELDS = [
        Scenario::PURCHASE => ['title', 'on', 'amount'],
        Scenario::CHANGE_ITEM => ['item_id', 'from', 'amount'],
        Scenario::LEAVE_OUT => ['item_id'],
        Scenario::MONTHLY => ['title', 'direction', 'on', 'amount'],
    ];

    /**
     * @param  mixed  $adjustments  as they were sent, because the fields depend on the type
     * @return array<string, mixed>
     */
    public static function for(mixed $adjustments, string $needed): array
    {
        $rules = ['adjustments' => [$needed, 'bail', 'list', 'min:1', 'max:'.Scenario::MAX_ADJUSTMENTS]];
        foreach (is_array($adjustments) ? array_slice($adjustments, 0, Scenario::MAX_ADJUSTMENTS) : [] as $index => $one) {
            $type = is_array($one) && is_string($one['type'] ?? null) ? $one['type'] : '';
            $fields = self::FIELDS[$type] ?? null;
            $at = "adjustments.{$index}";
            $rules += [$at => ['bail', $fields === null ? 'array' : 'array:type,'.implode(',', $fields)], "{$at}.type" => ['required', 'bail', 'string', Rule::in(array_keys(self::FIELDS))]];
            foreach ($fields ?? [] as $field) {
                $rules += self::field($at, $field);
            }
        }

        return $rules;
    }

    /** One item in two changes would depend on their order. */
    public static function after(Validator $validator): void
    {
        $adjustments = $validator->getData()['adjustments'] ?? null;
        $seen = [];
        foreach ($validator->errors()->isEmpty() && is_array($adjustments) ? $adjustments : [] as $index => $one) {
            $id = isset($one['item_id']) ? Str::lower($one['item_id']) : null;
            if ($id !== null && isset($seen[$id])) {
                $validator->errors()->add("adjustments.{$index}.item_id", __('planning::errors.item_twice'));
            }
            $seen[(string) $id] = $id;
        }
    }

    /**
     * @param  list<array<string, mixed>>  $adjustments  valid ones
     * @return list<Adjustment>
     */
    public static function normal(array $adjustments): array
    {
        /** @var list<Adjustment> $normal */
        $normal = array_map(function (array $one): array {
            $normal = ['type' => $one['type']];
            foreach (self::FIELDS[$one['type']] as $field) {
                $normal[$field] = match ($field) {
                    'item_id' => Str::lower($one[$field]),
                    'amount' => ['amount' => $one[$field]['amount'], 'currency' => $one[$field]['currency']],
                    default => $one[$field] ?? null,
                };
            }

            return $normal;
        }, $adjustments);

        return $normal;
    }

    /**
     * @return array<string, mixed>
     */
    private static function field(string $at, string $field): array
    {
        return match ($field) {
            'title' => ["{$at}.title" => ['sometimes', 'nullable', 'bail', 'string', 'max:150', SaveContactRequest::LINE]],
            'on' => ["{$at}.on" => ['required', 'bail', 'string', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before_or_equal:2200-12-31']],
            'from' => ["{$at}.from" => ['required', 'bail', 'string', 'date_format:Y-m', 'after_or_equal:1900-01', 'before_or_equal:2200-12']],
            'direction' => ["{$at}.direction" => ['required', 'bail', 'string', 'in:in,out']],
            'item_id' => ["{$at}.item_id" => ['required', 'bail', 'string', 'ulid']],
            default => [
                "{$at}.amount" => ['required', 'bail', new MoneyRule(allowZero: false)],
                "{$at}.amount.amount" => ['integer', 'max:'.AccountRules::MAX_AMOUNT],
                "{$at}.amount.currency" => ['bail', 'string', new KnownCurrency],
            ],
        };
    }
}
