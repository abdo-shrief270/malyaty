<?php

namespace App\Modules\Scheduled\Http\Requests;

use App\Modules\Currency\Rules\KnownCurrency;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Money\MoneyRule;
use App\Modules\Scheduled\Models\ScheduledItem;
use App\Modules\Scheduled\Support\ItemInput;
use App\Modules\Scheduled\Support\LoanParts;
use App\Modules\Scheduled\Support\Plan;
use App\Modules\Scheduled\Support\Schedule;
use App\Modules\Transactions\Support\EntryInput;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * For creating and changing an item. Whether the fields fit together is for Support\ItemInput.
 *
 * @phpstan-import-type ItemData from ItemInput
 */
final class SaveScheduledItemRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $needed = $this->isMethod('POST') ? 'required' : 'filled';

        return [
            'kind' => [$needed, 'bail', 'string', Rule::in(array_keys(ScheduledItem::KINDS))],
            'title' => [$needed, 'bail', 'string', 'max:'.ScheduledItem::MAX_TITLE, EntryInput::LINE],
            'account_id' => [$needed, 'bail', 'string', 'ulid'],
            'category_id' => ['sometimes', 'nullable', 'bail', 'string', 'ulid'],
            'contact_id' => ['sometimes', 'nullable', 'bail', 'string', 'ulid'],
            'posting_mode' => ['filled', Rule::in([ScheduledItem::AUTO, ScheduledItem::CONFIRM])],
            'schedule' => [$needed, 'bail', 'array:frequency,interval,starts_on,ends_on,total_occurrences'],
            // Any kind but a loan needs an amount (ItemInput).
            ...self::planRules(),
            'fee' => ['sometimes', 'nullable', 'bail', new MoneyRule(allowZero: false)],
            'purchase_id' => $this->isMethod('POST') ? ['filled', 'bail', 'string', 'ulid', 'prohibits:amount,total'] : ['prohibited'],
            ...self::scheduleRules('schedule.', 'required_with:schedule'),
        ];
    }

    /**
     * The terms of what is paid in parts, for a preview too.
     *
     * @return array<string, mixed>
     */
    public static function planRules(): array
    {
        $money = fn (string $field): array => [$field => ['filled', 'bail', new MoneyRule(allowZero: false)], $field.'.currency' => ['bail', 'string', new KnownCurrency]];

        return [
            ...$money('amount'),
            ...$money('total'),
            'total' => ['filled', 'bail', new MoneyRule(allowZero: false), 'prohibits:amount'],
            'direction' => ['filled', Rule::in([ScheduledItem::INFLOW, ScheduledItem::OUTFLOW])],
            'loan' => ['filled', 'bail', 'array:principal,annual_rate,method'],
            ...$money('loan.principal'),
            'loan.principal' => ['required_with:loan', 'bail', new MoneyRule(allowZero: false)],
            'loan.annual_rate' => ['required_with:loan', 'bail', 'string', 'regex:/^\d{1,3}(\.\d{1,4})?$/D'],
            'loan.method' => ['required_with:loan', Rule::in([LoanParts::FLAT, LoanParts::REDUCING])],
            'paid_before' => ['filled', 'integer:strict', 'min:0', 'max:'.(Plan::MAX_PAYMENTS - 1)],
            'turn' => ['filled', 'integer:strict', 'min:1', 'max:'.Plan::MAX_PAYMENTS],
            ...$money('fee'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function scheduleRules(string $prefix, string $needed): array
    {
        $date = ['bail', 'string', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before_or_equal:'.Schedule::LAST_DAY];

        return [
            $prefix.'frequency' => [$needed, 'bail', 'string', Rule::in(Schedule::FREQUENCIES)],
            $prefix.'interval' => ['filled', 'integer:strict', 'min:1', 'max:'.Schedule::MAX_INTERVAL],
            $prefix.'starts_on' => [$needed, ...$date],
            $prefix.'ends_on' => ['sometimes', 'nullable', 'prohibits:'.$prefix.'total_occurrences', ...$date],
            $prefix.'total_occurrences' => ['sometimes', 'nullable', 'integer:strict', 'min:1', 'max:'.Schedule::MAX_TOTAL],
        ];
    }

    /**
     * What the request sent, and nothing it left out.
     *
     * @return ItemData
     */
    public function fields(): array
    {
        $data = self::withMoney($this->safe()->except(['purchase_id']));
        foreach (['account_id', 'category_id', 'contact_id'] as $field) {
            if (isset($data[$field])) {
                $data[$field] = Str::lower($data[$field]);
            }
        }

        return $data;
    }

    public function purchaseId(): ?string
    {
        $id = $this->validated('purchase_id');

        return $id === null ? null : Str::lower($id);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function withMoney(array $data): array
    {
        foreach (['amount', 'total', 'fee', 'loan.principal'] as $field) {
            if (($amount = data_get($data, $field)) !== null) {
                data_set($data, $field, Money::fromArray($amount));
            }
        }

        return $data;
    }
}
