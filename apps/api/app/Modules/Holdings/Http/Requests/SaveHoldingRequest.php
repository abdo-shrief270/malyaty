<?php

namespace App\Modules\Holdings\Http\Requests;

use App\Modules\Contacts\Http\Requests\SaveContactRequest;
use App\Modules\Currency\Rules\KnownCurrency;
use App\Modules\Holdings\Models\Holding;
use App\Modules\Holdings\Models\MetalPrice;
use App\Modules\Holdings\Support\HoldingInput;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Money\MoneyRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * For adding and for changing a holding. How the fields fit together is decided in Support\HoldingInput.
 *
 * @phpstan-import-type HoldingData from HoldingInput
 */
final class SaveHoldingRequest extends FormRequest
{
    /** The bounds keep out years nobody means. */
    public const array DAY = ['bail', 'string', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before_or_equal:2200-12-31'];

    /** Above zero, as text. */
    public const array GRAMS = ['bail', 'string', 'regex:/\A(?=.*[1-9])\d{1,7}(\.\d{1,4})?\z/'];

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $isNew = $this->isMethod('POST');
        $amount = ['bail', new MoneyRule(allowZero: false)];

        return [
            'type' => $isNew ? ['required', 'bail', 'string', Rule::in(Holding::TYPES)] : ['prohibited'],
            'name' => [$isNew ? 'required' : 'filled', 'bail', 'string', 'max:150', SaveContactRequest::LINE],
            'visibility' => ['filled', Rule::in([Holding::VISIBILITY_WORKSPACE, Holding::VISIBILITY_PRIVATE])],
            'worth' => $isNew ? ['filled', 'bail', new MoneyRule] : ['prohibited'],
            'grams' => ['filled', ...self::GRAMS],
            'karat' => ['filled', 'bail', 'integer:strict', Rule::in(MetalPrice::KARATS)],
            'purchase_amount' => ['sometimes', 'nullable', ...$amount],
            'purchased_on' => ['sometimes', 'nullable', ...self::DAY],
            'is_zakatable' => ['filled', 'boolean:strict'],
            'return_rate' => ['sometimes', 'nullable', 'bail', 'string', 'regex:/\A\d{1,3}(\.\d{1,4})?\z/'],
            'payout_frequency' => ['sometimes', 'nullable', Rule::in(array_keys(Holding::FREQUENCIES))],
            'payout_amount' => ['sometimes', 'nullable', ...$amount],
            'payout_account_id' => ['sometimes', 'nullable', 'bail', 'string', 'ulid'],
            'matures_on' => ['sometimes', 'nullable', ...self::DAY],
            'plan_payouts' => ['filled', 'boolean:strict'],
            'is_archived' => $isNew ? ['prohibited'] : ['filled', 'boolean:strict'],
            'ended_on' => $isNew ? ['prohibited'] : ['filled', ...self::DAY],
            ...array_merge(...array_map(fn (string $field): array => [
                $field.'.amount' => ['integer', 'max:'.Holding::MAX_AMOUNT],
                $field.'.currency' => ['bail', 'string', new KnownCurrency],
            ], ['worth', 'purchase_amount', 'payout_amount'])),
        ];
    }

    /**
     * What the request sent, and nothing it left out.
     *
     * @return HoldingData
     */
    public function fields(): array
    {
        $data = $this->validated();
        foreach (['worth', 'purchase_amount', 'payout_amount'] as $field) {
            if (isset($data[$field])) {
                $data[$field] = Money::fromArray($data[$field]);
            }
        }
        if (isset($data['payout_account_id'])) {
            $data['payout_account_id'] = Str::lower($data['payout_account_id']);
        }

        return $data;
    }
}
