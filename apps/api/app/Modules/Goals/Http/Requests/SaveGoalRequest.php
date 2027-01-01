<?php

namespace App\Modules\Goals\Http\Requests;

use App\Modules\Contacts\Http\Requests\SaveContactRequest;
use App\Modules\Currency\Rules\KnownCurrency;
use App\Modules\Goals\Models\Goal;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Money\MoneyRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;

/** For starting and for changing a goal. */
final class SaveGoalRequest extends FormRequest
{
    /** The bounds keep out years nobody means and the sort key has no room for. */
    public const array DAY = ['bail', 'string', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before_or_equal:2200-12-31'];

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $isNew = $this->isMethod('POST');
        $needed = $isNew ? 'required' : 'filled';

        return [
            'name' => [$needed, 'bail', 'string', 'max:150', SaveContactRequest::LINE],
            'target' => [$needed, 'bail', new MoneyRule(allowZero: false)],
            'target.amount' => ['integer', 'max:'.Goal::MAX_AMOUNT],
            'target.currency' => ['bail', 'string', new KnownCurrency],
            'target_on' => ['sometimes', 'nullable', ...self::DAY],
            'account_id' => ['sometimes', 'nullable', 'bail', 'string', 'ulid'],
            'is_archived' => $isNew ? ['prohibited'] : ['filled', 'boolean:strict'],
        ];
    }

    /**
     * What the request sent, and nothing it left out.
     *
     * @return array{name?: string, target?: Money, target_on?: string|null, account_id?: string|null, is_archived?: bool}
     */
    public function fields(): array
    {
        $data = $this->validated();
        if (isset($data['target'])) {
            $data['target'] = Money::fromArray($data['target']);
        }
        if (isset($data['account_id'])) {
            $data['account_id'] = Str::lower($data['account_id']);
        }

        return $data;
    }
}
