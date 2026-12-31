<?php

namespace App\Modules\Projects\Http\Requests;

use App\Modules\Contacts\Http\Requests\SaveContactRequest;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Money\MoneyRule;
use App\Modules\Projects\Models\Project;
use Illuminate\Foundation\Http\FormRequest;

final class SaveMilestoneRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $needed = $this->isMethod('POST') ? 'required' : 'filled';

        return [
            'title' => [$needed, 'bail', 'string', 'max:150', SaveContactRequest::LINE],
            'amount' => [$needed, 'bail', new MoneyRule(allowZero: false)],
            'amount.amount' => ['integer', 'max:'.Project::MAX_AMOUNT],
            'due_on' => ['sometimes', 'nullable', ...SaveProjectRequest::DAY],
        ];
    }

    /**
     * What the request sent, and nothing it left out.
     *
     * @return array{title?: string, amount?: Money, due_on?: string|null}
     */
    public function fields(): array
    {
        $data = $this->validated();
        if (isset($data['amount'])) {
            $data['amount'] = Money::fromArray($data['amount']);
        }

        return $data;
    }
}
