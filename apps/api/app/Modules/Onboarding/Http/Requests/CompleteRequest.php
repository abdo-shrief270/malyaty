<?php

namespace App\Modules\Onboarding\Http\Requests;

use App\Modules\Accounts\Models\Account;
use App\Modules\Accounts\Support\AccountRules;
use App\Modules\Currency\Rules\KnownCurrency;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Money\MoneyRule;
use App\Modules\Onboarding\Support\Answers;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

final class CompleteRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'purpose' => ['required', Rule::in(array_keys(Answers::PURPOSES))],
            // A company has a name of its own. The others get one from us, to change later.
            'name' => ['nullable', 'required_if:purpose,business', 'bail', 'string', 'max:100', 'regex:/\A\P{Cc}+\z/u'],
            'currency' => ['required', 'bail', 'string', new KnownCurrency],
            'accounts' => ['present', 'list', 'max:'.Answers::MAX_ACCOUNTS],
            'accounts.*' => ['array:type,name,currency,balance'],
            'accounts.*.type' => ['required', Rule::in(Answers::ACCOUNT_TYPES)],
            'accounts.*.name' => ['required', 'bail', 'string', 'max:100', 'regex:/\A\P{Cc}+\z/u'],
            'accounts.*.currency' => ['required', 'bail', 'string', new KnownCurrency],
            'accounts.*.balance' => ['filled', 'bail', new MoneyRule(allowNegative: true)],
            'was_typed' => ['sometimes', 'boolean'],
        ];
    }

    /** @return list<callable> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            foreach ($this->input('accounts') as $index => $account) {
                $balance = $account['balance'] ?? null;
                $problem = match (true) {
                    $balance === null => null,
                    $balance['currency'] !== $account['currency'] => 'opening_balance_currency',
                    ! AccountRules::fits((string) (int) $balance['amount']) => 'opening_balance_too_large',
                    $account['type'] === Account::CREDIT_CARD && $balance['amount'] > 0 => 'opening_balance_of_card',
                    default => null,
                };
                if ($problem !== null) {
                    $validator->errors()->add("accounts.{$index}.balance", (string) __('accounts::errors.'.$problem));
                }
            }
        }];
    }

    /** @return array{purpose: string, name?: string|null, currency: string, accounts: list<array{type: string, name: string, currency: string, balance?: Money}>, was_typed: bool} */
    public function answers(): array
    {
        /** @var array{purpose: string, name?: string|null, currency: string, accounts: list<array{type: string, name: string, currency: string, balance?: array{amount: int, currency: string}}>} $data */
        $data = $this->validated();
        $accounts = array_map(function (array $account): array {
            if (isset($account['balance'])) {
                $account['balance'] = Money::fromArray($account['balance']);
            }

            return $account;
        }, $data['accounts']);

        return [...$data, 'accounts' => $accounts, 'was_typed' => $this->boolean('was_typed')];
    }
}
