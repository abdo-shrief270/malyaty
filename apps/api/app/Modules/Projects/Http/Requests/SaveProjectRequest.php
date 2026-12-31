<?php

namespace App\Modules\Projects\Http\Requests;

use App\Modules\Contacts\Http\Requests\SaveContactRequest;
use App\Modules\Currency\Rules\KnownCurrency;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Money\MoneyRule;
use App\Modules\Projects\Models\Project;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** For creating and for changing a project. What its fields are together is decided by the Action. */
final class SaveProjectRequest extends FormRequest
{
    private const array AMOUNTS = ['contract_amount', 'hourly_rate', 'budget'];

    /** The bounds keep out years nobody means and PostgreSQL has no date for. */
    public const array DAY = ['bail', 'string', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before_or_equal:2200-12-31'];

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $needed = $this->isMethod('POST') ? 'required' : 'filled';
        $day = ['sometimes', 'nullable', ...self::DAY];

        return [
            'contact_id' => [$needed, 'bail', 'string', 'ulid'],
            'name' => [$needed, 'bail', 'string', 'max:150', SaveContactRequest::LINE],
            'status' => ['filled', Rule::in(Project::STATUSES)],
            'billing_type' => [$needed, Rule::in(Project::BILLING_TYPES)],
            'currency' => ['filled', 'bail', 'string', new KnownCurrency],
            ...array_fill_keys(self::AMOUNTS, ['sometimes', 'nullable', 'bail', new MoneyRule(allowZero: false)]),
            ...array_fill_keys(array_map(fn (string $field) => "{$field}.amount", self::AMOUNTS), ['integer', 'max:'.Project::MAX_AMOUNT]),
            'starts_on' => $day,
            'ends_on' => $day,
            'notes' => ['sometimes', 'nullable', 'bail', 'string', 'max:2000', SaveContactRequest::TEXT],
        ];
    }

    /**
     * What the request sent, and nothing it left out.
     *
     * @return array{contact_id?: string, name?: string, status?: string, billing_type?: string, currency?: string, contract_amount?: Money|null, hourly_rate?: Money|null, budget?: Money|null, starts_on?: string|null, ends_on?: string|null, notes?: string|null}
     */
    public function fields(): array
    {
        $data = $this->validated();
        if (isset($data['contact_id'])) {
            $data['contact_id'] = Str::lower($data['contact_id']);
        }
        foreach (self::AMOUNTS as $field) {
            if (isset($data[$field])) {
                $data[$field] = Money::fromArray($data[$field]);
            }
        }

        return $data;
    }
}
