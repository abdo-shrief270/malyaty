<?php

namespace App\Modules\CostCenters\Http\Requests;

use App\Modules\Contacts\Http\Requests\SaveContactRequest;
use App\Modules\CostCenters\Models\AssetLog;
use App\Modules\Currency\Rules\KnownCurrency;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Money\MoneyRule;
use App\Modules\Transactions\Models\Transaction;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;

/** For a new log and for correcting one. What the whole log has to be is decided by the Actions. */
final class SaveAssetLogRequest extends FormRequest
{
    /** The bounds keep out years nobody means. */
    public const array DAY = ['bail', 'string', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before_or_equal:2200-12-31'];

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $isNew = $this->isMethod('POST');

        return [
            'logged_on' => ['filled', ...self::DAY],
            'odometer' => ['sometimes', 'nullable', 'bail', 'integer:strict', 'min:0', 'max:'.AssetLog::MAX_ODOMETER],
            'fuel_liters' => ['sometimes', 'nullable', 'bail', 'string', self::litres(...)],
            'is_full_tank' => ['filled', 'boolean:strict'],
            'note' => ['sometimes', 'nullable', 'bail', 'string', 'max:200', SaveContactRequest::LINE],
            // The expense is changed where all of them are.
            'amount' => $isNew ? ['filled', 'required_with:account_id,category_id', 'prohibits:transaction_id', 'bail', new MoneyRule(allowZero: false)] : ['prohibited'],
            'amount.amount' => ['integer', 'max:'.Transaction::MAX_AMOUNT],
            'amount.currency' => ['bail', 'string', new KnownCurrency],
            'account_id' => $isNew ? ['filled', 'required_with:amount', 'bail', 'string', 'ulid'] : ['prohibited'],
            'category_id' => $isNew ? ['filled', 'prohibits:transaction_id', 'bail', 'string', 'ulid'] : ['prohibited'],
            'transaction_id' => $isNew ? ['filled', 'bail', 'string', 'ulid'] : ['prohibited'],
        ];
    }

    /**
     * What the request sent, and nothing it left out.
     *
     * @return array{logged_on?: string, odometer?: int|null, fuel_liters?: numeric-string|null, is_full_tank?: bool, note?: string|null, amount?: Money, account_id?: string, category_id?: string, transaction_id?: string}
     */
    public function fields(): array
    {
        $data = $this->validated();
        if (isset($data['amount'])) {
            $data['amount'] = Money::fromArray($data['amount']);
        }
        foreach (['account_id', 'category_id', 'transaction_id'] as $field) {
            if (isset($data[$field])) {
                $data[$field] = Str::lower($data[$field]);
            }
        }

        return $data;
    }

    private static function litres(string $attribute, mixed $value, Closure $fail): void
    {
        // `\z`: a `$` lets a line end through.
        if (preg_match('/\A\d{1,6}(\.\d{1,2})?\z/', (string) $value) !== 1 || trim((string) $value, '0.') === '') {
            $fail((string) __('cost_centers::errors.litres_invalid'));
        }
    }
}
