<?php

namespace App\Modules\PeopleLedger\Http\Requests;

use App\Modules\Contacts\Http\Requests\SaveContactRequest;
use App\Modules\Contacts\Models\Due;
use App\Modules\Currency\Rules\KnownCurrency;
use App\Modules\Currency\Rules\TypedRate;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Money\MoneyRule;
use App\Modules\PeopleLedger\Support\Loans;
use App\Modules\Transactions\Models\Transaction;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

final class CreateLoanRequest extends FormRequest
{
    private const array DAY = ['bail', 'string', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before_or_equal:2200-12-31'];

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'direction' => ['required', 'bail', 'string', Rule::in(array_keys(Loans::DIRECTIONS))],
            'contact_id' => ['required', 'bail', 'string', 'ulid'],
            'amount' => ['required', 'bail', new MoneyRule(allowZero: false)],
            'amount.currency' => ['bail', 'string', new KnownCurrency],
            'account_id' => ['sometimes', 'nullable', 'bail', 'string', 'ulid'],
            'due_on' => ['sometimes', 'nullable', ...self::DAY],
            'title' => ['sometimes', 'nullable', 'bail', 'string', 'max:'.Due::MAX_TITLE, SaveContactRequest::LINE],
            'notes' => ['sometimes', 'nullable', 'bail', 'string', 'max:2000', SaveContactRequest::TEXT],
            // The rest is about the transaction. Without one it would be lost, and nobody told.
            ...($this->input('account_id') === null ? array_fill_keys(['occurred_on', 'category_id', 'description', 'tag_ids', 'fx_typed'], ['missing']) : [
                'occurred_on' => ['filled', ...self::DAY],
                'category_id' => ['sometimes', 'nullable', 'bail', 'string', 'ulid'],
                'description' => ['sometimes', 'nullable', 'bail', 'string', 'max:'.Transaction::MAX_DESCRIPTION, SaveContactRequest::LINE],
                'tag_ids' => ['sometimes', 'bail', 'array', 'list', 'max:'.Transaction::MAX_TAGS],
                'tag_ids.*' => ['bail', 'string', 'ulid'],
                'fx_typed' => ['sometimes', 'nullable', 'bail', 'array:rate,per', 'required_array_keys:rate,per'],
                'fx_typed.rate' => ['filled', 'bail', 'string', new TypedRate],
                'fx_typed.per' => ['filled', 'bail', 'string', new KnownCurrency],
            ]),
        ];
    }

    /**
     * @return array{direction: 'lent'|'borrowed', contact_id: string, amount: Money, account_id?: string|null, due_on?: string|null, title?: string|null, notes?: string|null, occurred_on?: string, category_id?: string|null, description?: string|null, tag_ids?: list<string>, fx_typed?: array{rate: string, per: string}|null}
     */
    public function loan(): array
    {
        $data = $this->validated();
        $data['amount'] = Money::fromArray($data['amount']);
        foreach (['contact_id', 'account_id', 'category_id'] as $field) {
            if (isset($data[$field])) {
                $data[$field] = Str::lower($data[$field]);
            }
        }
        if (isset($data['tag_ids'])) {
            $data['tag_ids'] = array_values(array_unique(array_map(Str::lower(...), $data['tag_ids'])));
        }

        /** @var array{direction: 'lent'|'borrowed', contact_id: string, amount: Money} $data */
        return $data;
    }
}
