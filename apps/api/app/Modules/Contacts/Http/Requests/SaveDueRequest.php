<?php

namespace App\Modules\Contacts\Http\Requests;

use App\Modules\Contacts\Models\Due;
use App\Modules\Currency\Rules\KnownCurrency;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Money\MoneyRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** For creating and for changing a due. What is fixed once something is settled is decided under a lock (Support\DueBook). */
final class SaveDueRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $creating = $this->isMethod('POST');
        $needed = $creating ? 'required' : 'filled';

        return [
            'contact_id' => [$needed, 'bail', 'string', 'ulid'],
            'direction' => [$needed, 'bail', 'string', Rule::in(Due::DIRECTIONS)],
            'title' => [$needed, 'bail', 'string', 'max:'.Due::MAX_TITLE, SaveContactRequest::LINE],
            'amount' => [$needed, 'bail', new MoneyRule(allowZero: false)],
            'amount.currency' => ['bail', 'string', new KnownCurrency],
            // The bounds keep out years nobody means and PostgreSQL has no date for.
            'due_on' => ['sometimes', 'nullable', 'bail', 'string', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before_or_equal:2200-12-31'],
            'notes' => ['sometimes', 'nullable', 'bail', 'string', 'max:2000', SaveContactRequest::TEXT],
            // The other kinds are made by their modules, and a due keeps its kind.
            ...($creating ? ['kind' => ['sometimes', Rule::in([Due::OTHER])]] : ['is_cancelled' => ['filled', 'boolean']]),
        ];
    }

    /**
     * What the request sent, and nothing it left out.
     *
     * @return array{contact_id?: string, direction?: string, title?: string, amount?: Money, due_on?: string|null, notes?: string|null, is_cancelled?: bool}
     */
    public function changes(): array
    {
        $data = $this->validated();
        unset($data['kind']);
        if (isset($data['contact_id'])) {
            $data['contact_id'] = Str::lower($data['contact_id']);
        }
        if (isset($data['amount'])) {
            $data['amount'] = Money::fromArray($data['amount']);
        }
        if (isset($data['is_cancelled'])) {
            $data['is_cancelled'] = $this->boolean('is_cancelled');
        }

        return $data;
    }

    /**
     * For a new due, of which the rules made sure that everything needed is there.
     *
     * @return array{contact_id: string, direction: string, title: string, amount: Money, due_on?: string|null, notes?: string|null}
     */
    public function newDue(): array
    {
        /** @var array{contact_id: string, direction: string, title: string, amount: Money, due_on?: string|null, notes?: string|null} $data */
        $data = $this->changes();

        return $data;
    }
}
