<?php

namespace App\Modules\Zakat\Http\Requests;

use App\Modules\Zakat\Models\ZakatProfile;
use App\Modules\Zakat\Support\Item;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

final class SaveZakatProfileRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'nisab_basis' => ['filled', Rule::in([ZakatProfile::GOLD, ZakatProfile::SILVER])],
            'calendar' => ['filled', Rule::in([ZakatProfile::HIJRI, ZakatProfile::GREGORIAN])],
            // The hijri calendar is known from 1300 on, which began in 1882.
            'hawl_starts_on' => ['sometimes', 'nullable', 'bail', 'string', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before_or_equal:2070-12-31'],
            'choices' => ['sometimes', 'array', 'list', 'max:500'],
            'choices.*' => ['array:type,id,counts'],
            'choices.*.type' => ['required', Rule::in(Item::TYPES)],
            'choices.*.id' => ['required', 'bail', 'string', 'ulid'],
            'choices.*.counts' => ['required', 'boolean:strict'],
        ];
    }

    /**
     * @return array{nisab_basis?: string, calendar?: string, hawl_starts_on?: string|null, choices?: list<array{type: string, id: string, counts: bool}>}
     */
    public function fields(): array
    {
        $data = $this->validated();
        if (isset($data['choices'])) {
            $data['choices'] = array_map(fn (array $choice): array => [...$choice, 'id' => Str::lower($choice['id'])], $data['choices']);
        }

        return $data;
    }
}
