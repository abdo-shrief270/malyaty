<?php

namespace App\Modules\Invoicing\Http\Requests;

use App\Modules\Contacts\Http\Requests\SaveContactRequest;
use App\Modules\Contacts\Models\Due;
use App\Modules\Currency\Rules\KnownCurrency;
use App\Modules\Invoicing\Models\Invoice;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Money\MoneyRule;
use App\Modules\Projects\Http\Requests\SaveProjectRequest;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** For writing a draft and for changing one. What its fields are together is decided by the Action. */
final class SaveInvoiceRequest extends FormRequest
{
    /** At most this much time on one invoice, on all its items together. */
    private const int MAX_TIME = 1000;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $id = ['bail', 'string', 'ulid'];
        $day = ['sometimes', 'nullable', ...SaveProjectRequest::DAY];

        return [
            'project_id' => ['sometimes', 'nullable', ...$id],
            'contact_id' => ['filled', ...$id],
            'currency' => ['filled', 'bail', 'string', new KnownCurrency],
            'number' => ['sometimes', 'nullable', 'bail', 'string', 'max:32', SaveContactRequest::LINE],
            'issued_on' => $day,
            'due_on' => $day,
            'language' => ['filled', Rule::in(Invoice::LANGUAGES)],
            'notes' => ['sometimes', 'nullable', 'bail', 'string', 'max:1000', SaveContactRequest::TEXT],
            'discount' => ['sometimes', 'nullable', 'bail', new MoneyRule],
            'discount.amount' => ['integer', 'max:'.Due::MAX_AMOUNT],
            'items' => [$this->isMethod('POST') ? 'required' : 'filled', 'bail', 'array', 'list', 'max:100', self::time(...)],
            'items.*' => ['bail', 'array'],
            'items.*.description' => ['required', 'bail', 'string', 'max:500', SaveContactRequest::TEXT, self::twoLines(...)],
            'items.*.quantity' => ['sometimes', 'nullable', 'bail', 'string', self::quantity(...)],
            'items.*.unit_amount' => ['sometimes', 'nullable', 'bail', new MoneyRule],
            'items.*.unit_amount.amount' => ['integer', 'max:'.Due::MAX_AMOUNT],
            'items.*.milestone_id' => ['sometimes', 'nullable', ...$id],
            'items.*.time_entry_ids' => ['sometimes', 'bail', 'array', 'list', self::ids(...)],
        ];
    }

    /**
     * What the request sent, and nothing it left out.
     *
     * @return array{project_id?: string|null, contact_id?: string, currency?: string, number?: string|null, issued_on?: string|null, due_on?: string|null, language?: string, notes?: string|null, discount?: Money|null, items?: list<array{description: string, quantity?: numeric-string|null, unit_amount?: Money|null, milestone_id?: string|null, time_entry_ids?: list<string>}>}
     */
    public function fields(): array
    {
        $data = $this->validated();
        foreach (['project_id', 'contact_id'] as $field) {
            if (isset($data[$field])) {
                $data[$field] = Str::lower($data[$field]);
            }
        }
        if (isset($data['discount'])) {
            $data['discount'] = Money::fromArray($data['discount']);
        }
        foreach ($data['items'] ?? [] as $index => $item) {
            $data['items'][$index] = [
                ...$item,
                'unit_amount' => isset($item['unit_amount']) ? Money::fromArray($item['unit_amount']) : null,
                'milestone_id' => isset($item['milestone_id']) ? Str::lower($item['milestone_id']) : null,
                'time_entry_ids' => array_map(Str::lower(...), $item['time_entry_ids'] ?? []),
            ];
        }

        return $data;
    }

    private static function twoLines(string $attribute, mixed $value, Closure $fail): void
    {
        if (substr_count(str_replace(["\r\n", "\r"], "\n", (string) $value), "\n") > 1) {
            $fail((string) __('invoicing::errors.two_lines'));
        }
    }

    private static function quantity(string $attribute, mixed $value, Closure $fail): void
    {
        // `\z`: a `$` lets a line end through.
        if (preg_match('/\A\d{1,9}(\.\d{1,2})?\z/', (string) $value) !== 1 || trim((string) $value, '0.') === '') {
            $fail((string) __('invoicing::errors.quantity_invalid'));
        }
    }

    private static function time(string $attribute, mixed $value, Closure $fail): void
    {
        $lists = array_filter(array_column((array) $value, 'time_entry_ids'), is_array(...));
        if (array_sum(array_map(count(...), $lists)) > self::MAX_TIME) {
            $fail((string) __('invoicing::errors.too_much_time', ['most' => self::MAX_TIME]));
        }
    }

    /** In one go: a rule for each of a thousand entries would take seconds. */
    private static function ids(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_array($value) || ! array_all($value, fn (mixed $id): bool => is_string($id) && Str::isUlid($id))) {
            $fail('validation.ulid')->translate();
        }
    }
}
