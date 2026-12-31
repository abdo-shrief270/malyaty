<?php

namespace App\Modules\Onboarding\Http\Requests;

use App\Modules\Currency\Rules\KnownCurrency;
use App\Modules\Kernel\Money\MoneyRule;
use App\Modules\Onboarding\Support\Answers;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class InterpretRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'question' => ['required', Rule::in(['purpose', 'name', 'accounts', 'currency', 'balances', 'review'])],
            'text' => ['required', 'string', 'max:1000'],
            'answers' => ['sometimes', 'array:purpose,name,currency,accounts'],
            'answers.purpose' => ['nullable', Rule::in(array_keys(Answers::PURPOSES))],
            'answers.name' => ['nullable', 'string', 'max:100'],
            'answers.currency' => ['nullable', 'string', new KnownCurrency],
            'answers.accounts' => ['sometimes', 'list', 'max:'.Answers::MAX_ACCOUNTS],
            'answers.accounts.*' => ['array:type,name,currency,balance'],
            'answers.accounts.*.type' => ['required', Rule::in(Answers::ACCOUNT_TYPES)],
            'answers.accounts.*.name' => ['required', 'string', 'max:100'],
            'answers.accounts.*.currency' => ['required', 'string', new KnownCurrency],
            'answers.accounts.*.balance' => ['nullable', 'bail', new MoneyRule(allowNegative: true)],
            'answers.accounts.*.balance.currency' => ['same:answers.accounts.*.currency'],
        ];
    }
}
