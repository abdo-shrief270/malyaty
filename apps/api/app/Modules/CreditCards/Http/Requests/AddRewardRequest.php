<?php

namespace App\Modules\CreditCards\Http\Requests;

use App\Modules\CreditCards\Models\CardReward;
use App\Modules\CreditCards\Models\CreditCard;
use App\Modules\Transactions\Support\EntryInput;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class AddRewardRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'kind' => ['required', 'bail', 'string', Rule::in([CreditCard::CASHBACK, CreditCard::POINTS])],
            'value' => ['required', 'bail', 'integer:strict', 'min:1', 'max:'.CardReward::MAX_VALUE],
            'earned_on' => ['filled', 'bail', 'string', 'date_format:Y-m-d', 'after_or_equal:1900-01-01'],
            'note' => ['sometimes', 'nullable', 'bail', 'string', 'max:'.CardReward::MAX_NOTE, EntryInput::LINE],
        ];
    }

    /**
     * @return array{kind: string, value: int, earned_on?: string, note?: string|null}
     */
    public function reward(): array
    {
        /** @var array{kind: string, value: int, earned_on?: string, note?: string|null} $data */
        $data = $this->validated();

        return $data;
    }
}
