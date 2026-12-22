<?php

namespace App\Modules\Admin\Http\Requests\Concerns;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\In;

/**
 * For the list requests of the panel (docs/03-api.md): `?filter[field]=value`, `?sort=-field`.
 *
 * @mixin FormRequest
 */
trait ReadsListQuery
{
    /** A yes-or-no filter arrives in the query string as text. */
    protected static function flagRule(): In
    {
        return Rule::in(['true', 'false', '1', '0']);
    }

    /**
     * @param  list<string>  $columns
     */
    protected static function sortRule(array $columns): In
    {
        return Rule::in([...$columns, ...array_map(fn (string $column) => '-'.$column, $columns)]);
    }

    /** The value of a yes-or-no filter, or null when it was not sent. */
    protected function flag(string $filter): ?bool
    {
        $value = $this->query('filter');
        $value = is_array($value) ? ($value[$filter] ?? null) : null;

        return $value === null || $value === '' ? null : in_array($value, ['true', '1'], true);
    }

    /** The value of a text filter, or null when it was not sent. */
    protected function text(string $filter): ?string
    {
        $value = $this->query('filter');
        $value = is_array($value) ? ($value[$filter] ?? null) : null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * `-name` as `['name', 'desc']`, or null when no order was asked for.
     *
     * @return array{0: string, 1: 'asc'|'desc'}|null
     */
    protected function sort(): ?array
    {
        $sort = $this->query('sort');
        if (! is_string($sort) || $sort === '') {
            return null;
        }

        return str_starts_with($sort, '-') ? [substr($sort, 1), 'desc'] : [$sort, 'asc'];
    }

    protected function search(): ?string
    {
        $search = $this->query('search');

        return is_string($search) && trim($search) !== '' ? trim($search) : null;
    }
}
