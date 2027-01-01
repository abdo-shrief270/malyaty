<?php

namespace App\Modules\PeopleLedger\Http\Requests;

use App\Modules\Contacts\Models\Due;
use App\Modules\PeopleLedger\Support\Loans;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

final class ListLoansRequest extends FormRequest
{
    /** As in GET /dues: sorting by the time of creation is sorting by id. */
    private const array SORTS = ['created_at' => 'id', 'due_on' => 'due_sort'];

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'sort' => ['sometimes', 'nullable', Rule::in(['created_at', '-created_at', 'due_on', '-due_on'])],
            'filter' => ['sometimes', 'nullable', 'array'],
            'filter.direction' => ['sometimes', 'nullable', 'bail', 'string', Rule::in(array_keys(Loans::DIRECTIONS))],
            'filter.contact_id' => ['sometimes', 'nullable', 'bail', 'string', 'ulid'],
            'filter.status' => ['sometimes', 'nullable', 'bail', 'string', 'max:100', function (string $attribute, mixed $value, Closure $fail): void {
                if (array_diff(explode(',', (string) $value), Due::STATUSES) !== []) {
                    $fail('validation.in')->translate();
                }
            }],
            'filter.overdue' => ['sometimes', 'nullable', Rule::in(['true', 'false', '1', '0'])],
        ];
    }

    /**
     * @param  string  $today  the day it is in the workspace
     * @return Builder<Due>
     */
    public function loans(string $today): Builder
    {
        $loans = Loans::query();
        if (($direction = $this->validated('filter.direction')) !== null) {
            $loans->where('direction', Loans::DIRECTIONS[$direction]);
        }
        if (($contactId = $this->validated('filter.contact_id')) !== null) {
            $loans->where('contact_id', Str::lower($contactId));
        }
        if (($status = $this->validated('filter.status')) !== null) {
            $loans->whereIn('status', explode(',', $status));
        }
        if (($overdue = $this->validated('filter.overdue')) !== null) {
            $loans->overdue($today, in_array($overdue, ['true', '1'], true));
        }

        return $loans;
    }

    /**
     * @return array{string, 'asc'|'desc'} column and direction
     */
    public function order(): array
    {
        $sort = $this->validated('sort') ?? '-created_at';

        return [self::SORTS[ltrim($sort, '-')], str_starts_with($sort, '-') ? 'desc' : 'asc'];
    }
}
