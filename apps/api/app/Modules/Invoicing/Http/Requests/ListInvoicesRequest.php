<?php

namespace App\Modules\Invoicing\Http\Requests;

use App\Modules\Invoicing\Models\Invoice;
use App\Modules\Projects\Http\Requests\SaveProjectRequest;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;

final class ListInvoicesRequest extends FormRequest
{
    private const string UNPAID = 'unpaid';

    private const string OVERDUE = 'overdue';

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $id = ['sometimes', 'nullable', 'bail', 'string', 'ulid'];
        $day = ['sometimes', 'nullable', ...SaveProjectRequest::DAY];

        return [
            'filter' => ['sometimes', 'nullable', 'array'],
            'filter.status' => ['sometimes', 'nullable', 'bail', 'string', 'max:100', self::statuses(...)],
            'filter.contact_id' => $id,
            'filter.project_id' => $id,
            'filter.issued_on' => ['sometimes', 'nullable', 'array:from,to'],
            'filter.issued_on.from' => $day,
            'filter.issued_on.to' => $day,
            'filter.search' => ['sometimes', 'nullable', 'string', 'max:100'],
        ];
    }

    /**
     * @param  string  $today  the day it is in the workspace
     * @return Builder<Invoice>
     */
    public function invoices(string $today): Builder
    {
        $invoices = Invoice::query();
        if (($status = $this->validated('filter.status')) !== null) {
            $statuses = explode(',', $status);
            $invoices->where(function (Builder $any) use ($statuses, $today): void {
                $any->whereIn('status', in_array(self::UNPAID, $statuses, true) ? [...$statuses, ...Invoice::UNPAID] : $statuses);
                if (in_array(self::OVERDUE, $statuses, true)) {
                    $any->orWhere(fn (Builder $late) => $late->overdue($today));
                }
            });
        }
        foreach (['contact_id', 'project_id'] as $field) {
            if (($id = $this->validated("filter.{$field}")) !== null) {
                $invoices->where($field, Str::lower($id));
            }
        }
        foreach (['from' => '>=', 'to' => '<='] as $end => $operator) {
            if (($day = $this->validated("filter.issued_on.{$end}")) !== null) {
                $invoices->where('issued_on', $operator, $day);
            }
        }
        if (($search = $this->validated('filter.search')) !== null) {
            $invoices->search($search);
        }

        return $invoices;
    }

    private static function statuses(string $attribute, mixed $value, Closure $fail): void
    {
        if (array_diff(explode(',', (string) $value), [...Invoice::STATUSES, self::UNPAID, self::OVERDUE]) !== []) {
            $fail('validation.in')->translate();
        }
    }
}
