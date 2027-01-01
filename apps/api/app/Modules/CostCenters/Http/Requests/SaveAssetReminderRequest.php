<?php

namespace App\Modules\CostCenters\Http\Requests;

use App\Modules\Contacts\Http\Requests\SaveContactRequest;
use App\Modules\CostCenters\Models\AssetLog;
use App\Modules\Currency\Rules\KnownCurrency;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Money\MoneyRule;
use App\Modules\Transactions\Models\Transaction;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;

/** For a new reminder and for changing one. What fits together is decided by the Action. */
final class SaveAssetReminderRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $number = fn (int $max): array => ['sometimes', 'nullable', 'bail', 'integer:strict', 'min:1', "max:{$max}"];

        return [
            'title' => [$this->isMethod('POST') ? 'required' : 'filled', 'bail', 'string', 'max:150', SaveContactRequest::LINE],
            'due_on' => ['sometimes', 'nullable', ...SaveAssetLogRequest::DAY],
            'due_odometer' => $number(AssetLog::MAX_ODOMETER),
            'repeat_months' => $number(120),
            'repeat_distance' => $number(1_000_000),
            'amount' => ['sometimes', 'nullable', 'bail', new MoneyRule(allowZero: false)],
            'amount.amount' => ['integer', 'max:'.Transaction::MAX_AMOUNT],
            'amount.currency' => ['bail', 'string', new KnownCurrency],
            'scheduled_item_id' => ['sometimes', 'nullable', 'bail', 'string', 'ulid'],
        ];
    }

    /**
     * What the request sent, and nothing it left out.
     *
     * @return array{title?: string, due_on?: string|null, due_odometer?: int|null, repeat_months?: int|null, repeat_distance?: int|null, amount?: Money|null, scheduled_item_id?: string|null}
     */
    public function fields(): array
    {
        $data = $this->validated();
        if (isset($data['amount'])) {
            $data['amount'] = Money::fromArray($data['amount']);
        }
        if (isset($data['scheduled_item_id'])) {
            $data['scheduled_item_id'] = Str::lower($data['scheduled_item_id']);
        }

        return $data;
    }
}
