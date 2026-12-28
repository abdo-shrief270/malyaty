<?php

namespace App\Modules\Accounts\Http\Requests;

use App\Modules\Accounts\Models\Reconciliation;
use App\Modules\Currency\Rules\KnownCurrency;
use App\Modules\Currency\Rules\TypedRate;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Money\MoneyRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;

/** The shape of it. Whether the day, the currency and the category fit the account is decided under its lock. */
final class ReconcileAccountRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'statement_balance' => ['required', 'bail', new MoneyRule(allowNegative: true)],
            'app_balance' => ['required', 'bail', new MoneyRule(allowNegative: true)],
            'statement_on' => ['filled', ...AccountBalanceRequest::DAY],
            'note' => ['sometimes', 'nullable', 'bail', 'string', 'max:'.Reconciliation::MAX_NOTE, 'regex:/\A\P{Cc}+\z/u'],
            'category_id' => ['sometimes', 'nullable', 'bail', 'string', 'ulid'],
            'fx_typed' => ['sometimes', 'nullable', 'bail', 'array:rate,per', 'required_array_keys:rate,per'],
            'fx_typed.rate' => ['filled', 'bail', 'string', new TypedRate],
            'fx_typed.per' => ['filled', 'bail', 'string', new KnownCurrency],
        ];
    }

    /**
     * @return array{statement_balance: Money, app_balance: Money, statement_on?: string, note?: string|null, category_id?: string|null, fx_typed?: array{rate: string, per: string}|null}
     */
    public function fields(): array
    {
        $data = $this->validated();
        if (isset($data['category_id'])) {
            $data['category_id'] = Str::lower($data['category_id']);
        }
        foreach (['statement_balance', 'app_balance'] as $field) {
            $data[$field] = Money::fromArray($data[$field]);
        }

        /** @var array{statement_balance: Money, app_balance: Money} $data */
        return $data;
    }
}
