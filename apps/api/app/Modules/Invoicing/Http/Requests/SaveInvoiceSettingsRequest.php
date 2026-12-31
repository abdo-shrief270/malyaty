<?php

namespace App\Modules\Invoicing\Http\Requests;

use App\Modules\Contacts\Http\Requests\SaveContactRequest;
use App\Modules\Invoicing\Models\Invoice;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class SaveInvoiceSettingsRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $text = fn (int $max, string $rule = SaveContactRequest::TEXT): array => ['sometimes', 'nullable', 'bail', 'string', "max:{$max}", $rule];
        $number = fn (int $min, int $max): array => ['filled', 'bail', 'integer', "between:{$min},{$max}"];

        return [
            'business_name' => $text(100, SaveContactRequest::LINE),
            'tagline' => $text(150, SaveContactRequest::LINE),
            'address' => $text(500),
            'payment_details' => $text(1000),
            'default_notes' => $text(1000),
            'default_language' => ['filled', Rule::in(Invoice::LANGUAGES)],
            'due_days' => $number(0, 365),
            'prefix' => $text(20, SaveContactRequest::LINE),
            'next_number' => $number(1, 999_999_999),
            'digits' => $number(1, 9),
        ];
    }

    /**
     * What the request sent, and nothing it left out.
     *
     * @return array{business_name?: string|null, tagline?: string|null, address?: string|null, payment_details?: string|null, default_notes?: string|null, default_language?: string, due_days?: int, prefix?: string|null, next_number?: int, digits?: int}
     */
    public function fields(): array
    {
        $data = $this->validated();
        foreach (['due_days', 'next_number', 'digits'] as $field) {
            if (isset($data[$field])) {
                $data[$field] = (int) $data[$field];
            }
        }

        return $data;
    }
}
