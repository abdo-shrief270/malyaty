<?php

namespace App\Modules\CreditCards\Http\Requests;

use App\Modules\CreditCards\Models\CreditCard;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Money\MoneyRule;
use App\Modules\Transactions\Models\Transaction;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** All settings at once. What is not sent has its default, in Actions\SaveCard. */
final class SaveCardRequest extends FormRequest
{
    private const array AMOUNTS = ['limit', 'annual_fee', 'late_fee'];

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $day = ['required', 'bail', 'integer:strict', 'min:1', 'max:31'];
        $percent = fn (int $decimals, string ...$more): array => ['filled', 'bail', 'string', "regex:/^\\d{1,3}(\\.\\d{1,{$decimals}})?$/D", ...$more];
        $fee = fn (string $field): array => [$field => ['filled', 'bail', new MoneyRule], $field.'.amount' => ['integer', 'max:'.Transaction::MAX_AMOUNT]];
        $takesFee = ((array) $this->input('annual_fee'))['amount'] ?? 0;

        return [
            'limit' => ['required', 'bail', new MoneyRule(allowZero: false)],
            'limit.amount' => ['integer', 'max:'.Transaction::MAX_AMOUNT],
            'statement_day' => $day,
            'due_day' => $day,
            'min_payment_percent' => $percent(2, 'numeric', 'gt:0', 'max:100'),
            'monthly_interest_rate' => $percent(4, 'numeric', 'max:99.9999'),
            ...$fee('annual_fee'),
            'annual_fee_month' => [Rule::requiredIf(is_int($takesFee) && $takesFee > 0), 'nullable', 'integer:strict', 'min:1', 'max:12'],
            ...$fee('late_fee'),
            'cash_advance_fee_percent' => $percent(2, 'numeric', 'max:100'),
            'reward_type' => ['filled', Rule::in(CreditCard::REWARD_TYPES)],
            'reward_rate' => $percent(4, 'numeric', 'max:99.9999'),
        ];
    }

    /**
     * @return array{limit: Money, statement_day: int, due_day: int, min_payment_percent?: string, monthly_interest_rate?: string, annual_fee?: Money, annual_fee_month?: int|null, late_fee?: Money, cash_advance_fee_percent?: string, reward_type?: string, reward_rate?: string}
     */
    public function settings(): array
    {
        $data = $this->validated();
        foreach (self::AMOUNTS as $field) {
            if (isset($data[$field])) {
                $data[$field] = Money::fromArray($data[$field]);
            }
        }
        /** @var array{limit: Money, statement_day: int, due_day: int} $data */

        return $data;
    }
}
