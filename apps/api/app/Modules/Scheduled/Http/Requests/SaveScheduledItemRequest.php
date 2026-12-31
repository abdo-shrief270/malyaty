<?php

namespace App\Modules\Scheduled\Http\Requests;

use App\Modules\Currency\Rules\KnownCurrency;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Money\MoneyRule;
use App\Modules\Scheduled\Models\ScheduledItem;
use App\Modules\Scheduled\Support\ItemInput;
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
            'amount' => [$needed, 'bail', new MoneyRule(allowZero: false)],
            'amount.currency' => ['bail', 'string', new KnownCurrency],
            'account_id' => [$needed, 'bail', 'string', 'ulid'],
            'category_id' => ['sometimes', 'nullable', 'bail', 'string', 'ulid'],
            'contact_id' => ['sometimes', 'nullable', 'bail', 'string', 'ulid'],
            'posting_mode' => ['filled', Rule::in([ScheduledItem::AUTO, ScheduledItem::CONFIRM])],
            'schedule' => [$needed, 'bail', 'array:frequency,interval,starts_on,ends_on,total_occurrences'],
            ...self::scheduleRules('schedule.', 'required_with:schedule'),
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
        $data = $this->validated();
        foreach (['account_id', 'category_id', 'contact_id'] as $field) {
            if (isset($data[$field])) {
                $data[$field] = Str::lower($data[$field]);
            }
        }
        if (isset($data['amount'])) {
            $data['amount'] = Money::fromArray($data['amount']);
        }

        return $data;
    }

    /**
     * For a new one, of which the rules made sure that everything needed is there.
     *
     * @return array{kind: string, title: string, amount: Money, account_id: string, category_id?: string|null, contact_id?: string|null, posting_mode?: string, schedule: array{frequency: string, interval?: int, starts_on: string, ends_on?: string|null, total_occurrences?: int|null}}
     */
    public function newItem(): array
    {
        /** @var array{kind: string, title: string, amount: Money, account_id: string, schedule: array{frequency: string, starts_on: string}} $data */
        $data = $this->fields();

        return $data;
    }
}
