<?php

namespace App\Modules\Contacts\Http\Requests;

use App\Modules\Contacts\Models\Due;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

final class ListDuesRequest extends FormRequest
{
    /** Sorting by the time of creation is sorting by id: a ULID begins with it. */
    private const array SORTS = ['created_at' => 'id', 'due_on' => 'due_sort'];

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $date = ['sometimes', 'nullable', 'bail', 'string', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before_or_equal:2200-12-31'];

        return [
            'sort' => ['sometimes', 'nullable', Rule::in(['created_at', '-created_at', 'due_on', '-due_on'])],
            'filter' => ['sometimes', 'nullable', 'array'],
            'filter.contact_id' => ['sometimes', 'nullable', 'bail', 'string', 'ulid'],
            'filter.direction' => ['sometimes', 'nullable', Rule::in(Due::DIRECTIONS)],
            'filter.kind' => ['sometimes', 'nullable', Rule::in(array_keys(Due::KINDS))],
            'filter.status' => ['sometimes', 'nullable', 'bail', 'string', 'max:100', self::statuses(...)],
            'filter.due_on' => ['sometimes', 'nullable', 'array:from,to'],
            'filter.due_on.from' => $date,
            'filter.due_on.to' => $date,
            'filter.overdue' => ['sometimes', 'nullable', Rule::in(['true', 'false', '1', '0'])],
        ];
    }

    /**
     * @param  Builder<Due>  $dues
     * @param  string  $today  the day it is in the workspace
     * @return Builder<Due>
     */
    public function filter(Builder $dues, string $today): Builder
    {
        foreach (['direction', 'kind'] as $field) {
            if (($value = $this->validated("filter.{$field}")) !== null) {
                $dues->where($field, $value);
            }
        }
        if (($contactId = $this->validated('filter.contact_id')) !== null) {
            $dues->where('contact_id', Str::lower($contactId));
        }
        if (($status = $this->validated('filter.status')) !== null) {
            $dues->whereIn('status', explode(',', $status));
        }
        foreach (['from' => '>=', 'to' => '<='] as $end => $operator) {
            if (($day = $this->validated("filter.due_on.{$end}")) !== null) {
                $dues->where('due_on', $operator, $day);
            }
        }
        if (($overdue = $this->validated('filter.overdue')) !== null) {
            $dues->overdue($today, in_array($overdue, ['true', '1'], true));
        }

        return $dues;
    }

    /**
     * @return array{string, 'asc'|'desc'} column and direction
     */
    public function order(): array
    {
        $sort = $this->validated('sort') ?? '-created_at';

        return [self::SORTS[ltrim($sort, '-')], str_starts_with($sort, '-') ? 'desc' : 'asc'];
    }

    private static function statuses(string $attribute, mixed $value, Closure $fail): void
    {
        if (array_diff(explode(',', (string) $value), Due::STATUSES) !== []) {
            $fail('validation.in')->translate();
        }
    }
}
