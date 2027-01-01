<?php

namespace App\Modules\SharedExpenses\Http\Requests;

use App\Modules\Contacts\Http\Requests\SaveContactRequest;
use App\Modules\Contacts\Models\Due;
use App\Modules\Currency\Rules\KnownCurrency;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Money\MoneyRule;
use App\Modules\SharedExpenses\Actions\CreateSharedExpense;
use App\Modules\SharedExpenses\Models\SharedExpense;
use App\Modules\SharedExpenses\Support\Division;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Support\EntryInput;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * POST, with either `transaction_id` or the fields of a new expense, and PATCH. What the parts come to is for Division.
 *
 * @phpstan-import-type ShareInput from Division
 * @phpstan-import-type NewExpense from CreateSharedExpense
 */
final class SaveSharedExpenseRequest extends FormRequest
{
    /** What a new expense takes as in POST /transactions: EntryInput checks it. */
    private const array EXPENSE = ['account_id', 'amount', 'occurred_on', 'description', 'contact_id', 'tag_ids', 'fx_typed'];

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $isNew = $this->isMethod('POST');
        $method = $this->input('split_method');

        return [
            'title' => [$isNew ? 'required' : 'filled', 'bail', 'string', 'max:'.Due::MAX_TITLE, SaveContactRequest::LINE],
            'group_label' => ['sometimes', 'nullable', 'bail', 'string', 'max:'.SharedExpense::MAX_GROUP, SaveContactRequest::LINE],
            'due_on' => ['sometimes', 'nullable', 'bail', 'string', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before_or_equal:2200-12-31'],
            'category_id' => ['sometimes', 'nullable', 'bail', 'string', 'ulid'],
            ...($isNew && $this->input('transaction_id') === null
                ? ['transaction_id' => ['sometimes', 'nullable']]
                : ['transaction_id' => $isNew ? ['bail', 'string', 'ulid'] : ['missing'], ...array_fill_keys(self::EXPENSE, ['missing'])]),
            // The two say something only together.
            'split_method' => [$isNew ? 'required' : 'required_with:shares', 'bail', 'string', Rule::in(SharedExpense::METHODS)],
            'shares' => [$isNew ? 'required' : 'required_with:split_method', 'bail', 'array', 'list', 'min:1', 'max:'.SharedExpense::MAX_SHARES],
            'shares.*' => ['bail', 'array:contact_id,amount,percent'],
            'shares.*.contact_id' => ['sometimes', 'nullable', 'bail', 'string', 'ulid'],
            'shares.*.amount' => $method === SharedExpense::EXACT ? ['required', 'bail', new MoneyRule] : ['missing'],
            'shares.*.amount.currency' => ['bail', 'string', new KnownCurrency],
            'shares.*.percent' => $method === SharedExpense::PERCENT ? ['required', 'bail', 'string', 'regex:/\A(100|\d{1,2})(\.\d{1,2})?\z/'] : ['missing'],
        ];
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty() || ! is_array($this->input('shares'))) {
                return;
            }
            $shares = $this->shares();
            $say = fn (string $field, string $message) => $validator->errors()->add($field, __('shared_expenses::errors.'.$message));
            $seen = [];
            foreach ($shares as $index => $share) {
                $key = $share['contact_id'] ?? '';
                if (isset($seen[$key])) {
                    $say("shares.{$index}.contact_id", $key === '' ? 'one_own_part' : 'contact_twice');
                }
                $seen[$key] = true;
            }
            if (array_keys($seen) === ['']) {
                $say('shares', 'nobody_to_share_with');
            }
            if ($this->input('split_method') === SharedExpense::PERCENT && array_sum(array_column($shares, 'percent')) !== Division::WHOLE) {
                $say('shares', 'percent_do_not_add_up');
            }
        }];
    }

    /**
     * For CreateSharedExpense.
     *
     * @return array{title: string, split_method: string, shares: non-empty-list<ShareInput>, group_label?: string|null, due_on?: string|null, category_id?: string|null, transaction_id?: string, expense?: NewExpense}
     */
    public function newSplit(): array
    {
        $data = $this->change();
        $transactionId = $this->validated('transaction_id');
        if ($transactionId !== null) {
            $data['transaction_id'] = Str::lower($transactionId);
        } else {
            $expense = EntryInput::newEntry(['type' => Transaction::EXPENSE, ...$this->only(self::EXPENSE)]);
            unset($expense['type']);
            $data['expense'] = $expense;
        }

        /** @var array{title: string, split_method: string, shares: non-empty-list<ShareInput>} $data */
        return $data;
    }

    /**
     * For UpdateSharedExpense.
     *
     * @return array{title?: string, group_label?: string|null, due_on?: string|null, category_id?: string|null, split_method?: string, shares?: non-empty-list<ShareInput>}
     */
    public function change(): array
    {
        $data = Arr::except($this->validated(), 'transaction_id');
        if (isset($data['category_id'])) {
            $data['category_id'] = Str::lower($data['category_id']);
        }
        if (isset($data['shares'])) {
            $data['shares'] = $this->shares();
        }

        /** @var array{title?: string} $data */
        return $data;
    }

    /**
     * From the input and not from what the validator gives back, which leaves out a share that says nothing: the own part of
     * an equal split.
     *
     * @return list<ShareInput>
     */
    private function shares(): array
    {
        return array_values(array_map(function (array $share): array {
            $contactId = $share['contact_id'] ?? null;

            return [
                'contact_id' => $contactId === null ? null : Str::lower($contactId),
                ...(isset($share['amount']) ? ['amount' => Money::fromArray($share['amount'])] : []),
                ...(isset($share['percent']) ? ['percent' => self::hundredths($share['percent'])] : []),
            ];
        }, (array) $this->input('shares')));
    }

    private static function hundredths(string $percent): int
    {
        [$whole, $part] = [...explode('.', $percent), ''];

        return (int) $whole * 100 + (int) str_pad($part, 2, '0');
    }
}
