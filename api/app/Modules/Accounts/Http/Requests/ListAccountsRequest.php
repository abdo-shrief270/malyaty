<?php

namespace App\Modules\Accounts\Http\Requests;

use App\Modules\Accounts\Models\Account;
use App\Modules\Currency\Rules\KnownCurrency;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class ListAccountsRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'filter' => ['sometimes', 'nullable', 'array'],
            'filter.type' => ['sometimes', 'nullable', Rule::in(Account::TYPES)],
            'filter.is_archived' => ['sometimes', 'nullable', Rule::in(['true', 'false', '1', '0'])],
            'filter.visibility' => ['sometimes', 'nullable', Rule::in([Account::VISIBILITY_WORKSPACE, Account::VISIBILITY_PRIVATE])],
            'filter.currency' => ['sometimes', 'nullable', new KnownCurrency],
        ];
    }

    /**
     * @return array<string, string|bool> by column, only what the request filters by
     */
    public function filters(): array
    {
        $filters = array_filter([
            'type' => $this->validated('filter.type'),
            'visibility' => $this->validated('filter.visibility'),
            'currency' => $this->validated('filter.currency'),
        ]);
        $archived = $this->validated('filter.is_archived');

        return $archived === null ? $filters : [...$filters, 'is_archived' => in_array($archived, ['true', '1'], true)];
    }
}
