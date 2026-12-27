<?php

namespace App\Modules\Contacts\Http\Requests;

use App\Modules\Currency\Rules\KnownCurrency;
use App\Modules\Currency\Rules\TypedRate;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Money\MoneyRule;
use App\Modules\Transactions\Models\Transaction;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** One of two: a payment that is recorded now (`account_id`), or a transaction that is there (`transaction_id`). */
final class SettleDueRequest extends FormRequest
{
    private const array TO_RECORD = ['account_id', 'paid', 'occurred_on', 'category_id', 'description', 'tag_ids', 'fx_typed', 'status'];

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $amount = ['bail', new MoneyRule(allowZero: false)];
        if ($this->isLink()) {
            return [
                ...array_fill_keys(self::TO_RECORD, ['missing']),
                'transaction_id' => ['required', 'bail', 'string', 'ulid'],
                'amount' => ['filled', ...$amount],
                'amount.currency' => ['bail', 'string', new KnownCurrency],
            ];
        }

        return [
            'account_id' => ['required', 'bail', 'string', 'ulid'],
            'amount' => ['filled', ...$amount],
            'amount.currency' => ['bail', 'string', new KnownCurrency],
            'paid' => ['filled', ...$amount],
            'paid.currency' => ['bail', 'string', new KnownCurrency],
            'occurred_on' => ['filled', 'bail', 'string', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before_or_equal:2200-12-31'],
            'category_id' => ['sometimes', 'nullable', 'bail', 'string', 'ulid'],
            'description' => ['sometimes', 'nullable', 'bail', 'string', 'max:'.Transaction::MAX_DESCRIPTION, SaveContactRequest::LINE],
            'tag_ids' => ['sometimes', 'bail', 'array', 'list', 'max:'.Transaction::MAX_TAGS],
            'tag_ids.*' => ['bail', 'string', 'ulid'],
            'fx_typed' => ['sometimes', 'nullable', 'bail', 'array:rate,per', 'required_array_keys:rate,per'],
            'fx_typed.rate' => ['filled', 'bail', 'string', new TypedRate],
            'fx_typed.per' => ['filled', 'bail', 'string', new KnownCurrency],
            'status' => ['filled', Rule::in([Transaction::DRAFT, Transaction::PENDING, Transaction::POSTED])],
        ];
    }

    public function isLink(): bool
    {
        return $this->has('transaction_id');
    }

    public function transactionId(): string
    {
        return Str::lower((string) $this->validated('transaction_id'));
    }

    /** What a link says of it, null for as much as fits. */
    public function amount(): ?Money
    {
        $amount = $this->validated('amount');

        return $amount === null ? null : Money::fromArray($amount);
    }

    /**
     * What a payment that is recorded now says, and nothing it leaves out.
     *
     * @return array{account_id: string, amount?: Money, paid?: Money, occurred_on?: string, category_id?: string|null, description?: string|null, tag_ids?: list<string>, fx_typed?: array{rate: string, per: string}|null, status?: string}
     */
    public function fields(): array
    {
        $data = Arr::only($this->validated(), [...self::TO_RECORD, 'amount']);
        foreach (['account_id', 'category_id'] as $field) {
            if (isset($data[$field])) {
                $data[$field] = Str::lower($data[$field]);
            }
        }
        foreach (['amount', 'paid'] as $field) {
            if (isset($data[$field])) {
                $data[$field] = Money::fromArray($data[$field]);
            }
        }
        if (isset($data['tag_ids'])) {
            $data['tag_ids'] = array_values(array_unique(array_map(Str::lower(...), $data['tag_ids'])));
        }

        /** @var array{account_id: string} $data */
        return $data;
    }
}
