<?php

namespace App\Modules\Accounts\Http\Requests;

use App\Modules\Accounts\Models\Account;
use App\Modules\Currency\Rules\KnownCurrency;
use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Money\MoneyRule;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** For creating and for changing an account. What fits the type and the balances is decided by the Actions. */
final class SaveAccountRequest extends FormRequest
{
    private const string FIRST_DAY = '1900-01-01';

    /** As many digits as no name of a bank has and every card and account number has. */
    private const int NUMBER_DIGITS = 8;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $creating = $this->isMethod('POST');
        $required = $creating ? 'required' : 'filled';

        return [
            'name' => [$required, 'bail', 'string', 'max:100', 'regex:/\A\P{Cc}+\z/u'],
            'currency' => [$required, 'bail', 'string', new KnownCurrency],
            'opening_balance' => ['filled', 'bail', new MoneyRule(allowNegative: true)],
            // A day in the future would put money in the balance that is not there yet.
            'opening_on' => [$creating ? 'nullable' : 'filled', 'bail', 'string', 'date_format:Y-m-d', 'after_or_equal:'.self::FIRST_DAY, 'before_or_equal:'.app(ExchangeRates::class)->today()],
            'institution' => ['nullable', 'bail', 'string', 'max:100', 'regex:/\A\P{Cc}+\z/u', $this->withoutNumber(...)],
            // Refused when it is longer, never cut: nobody should believe that a whole number is welcome here.
            'last_four' => ['nullable', 'bail', 'string', 'regex:/\A[0-9]{4}\z/'],
            'visibility' => ['filled', Rule::in([Account::VISIBILITY_WORKSPACE, Account::VISIBILITY_PRIVATE])],
            'include_in_safe_to_spend' => ['filled', 'boolean'],
            // Not the client's to set. Branches come with WP-207.
            'current_balance' => ['prohibited'],
            'owner_user_id' => ['prohibited'],
            'branch_id' => ['prohibited'],
            ...($creating ? [
                'type' => ['required', Rule::in(Account::TYPES)],
                'holder_user_id' => ['nullable', 'bail', 'string', 'ulid'],
            ] : [
                'type' => ['prohibited'],
                'holder_user_id' => ['prohibited'],
                // Restoring only: POST /accounts/{id}/archive archives.
                'is_archived' => ['sometimes', 'filled', 'boolean', 'declined'],
                'sort' => ['filled', 'integer', 'min:0', 'max:'.Account::MAX_SORT],
            ]),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'last_four.string' => (string) __('accounts::errors.last_four_only'),
            'last_four.regex' => (string) __('accounts::errors.last_four_only'),
        ];
    }

    /**
     * What the request sent, and nothing it left out.
     *
     * @return array{type?: string, name?: string, currency?: string, opening_balance?: Money, opening_on?: string, institution?: string|null, last_four?: string|null, visibility?: string, holder_user_id?: string|null, include_in_safe_to_spend?: bool, is_archived?: false, sort?: int}
     */
    public function fields(): array
    {
        $data = $this->safe()->except(['current_balance', 'owner_user_id', 'branch_id']);
        if (isset($data['opening_balance'])) {
            $data['opening_balance'] = Money::fromArray($data['opening_balance']);
        }
        if (isset($data['holder_user_id'])) {
            $data['holder_user_id'] = Str::lower($data['holder_user_id']);
        }
        if (isset($data['include_in_safe_to_spend'])) {
            $data['include_in_safe_to_spend'] = $this->boolean('include_in_safe_to_spend');
        }
        if (isset($data['is_archived'])) {
            $data['is_archived'] = false;
        }
        if (isset($data['sort'])) {
            $data['sort'] = $this->integer('sort');
        }

        return $data;
    }

    private function withoutNumber(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && preg_match_all('/\p{Nd}/u', $value) >= self::NUMBER_DIGITS) {
            $fail((string) __('accounts::errors.institution_with_number'));
        }
    }
}
