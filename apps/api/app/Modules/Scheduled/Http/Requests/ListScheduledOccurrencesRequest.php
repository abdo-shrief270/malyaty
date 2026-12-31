<?php

namespace App\Modules\Scheduled\Http\Requests;

use App\Modules\Scheduled\Models\ScheduledItem;
use App\Modules\Scheduled\Models\ScheduledOccurrence;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

final class ListScheduledOccurrencesRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $date = ['sometimes', 'nullable', 'bail', 'string', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before_or_equal:2200-12-31'];

        return [
            'sort' => ['sometimes', 'nullable', Rule::in(['due_on', '-due_on'])],
            'filter' => ['sometimes', 'nullable', 'array'],
            'filter.scheduled_item_id' => ['sometimes', 'nullable', 'bail', 'string', 'ulid'],
            'filter.direction' => ['sometimes', 'nullable', Rule::in([ScheduledItem::INFLOW, ScheduledItem::OUTFLOW])],
            'filter.status' => ['sometimes', 'nullable', 'bail', 'string', 'max:100', function (string $attribute, mixed $value, Closure $fail): void {
                if (array_diff(explode(',', (string) $value), ScheduledOccurrence::STATUSES) !== []) {
                    $fail('validation.in')->translate();
                }
            }],
            'filter.due_on' => ['sometimes', 'nullable', 'array:from,to'],
            'filter.due_on.from' => $date,
            'filter.due_on.to' => $date,
        ];
    }

    /**
     * @param  Builder<ScheduledOccurrence>  $occurrences
     * @return Builder<ScheduledOccurrence>
     */
    public function filter(Builder $occurrences): Builder
    {
        $itemId = $this->validated('filter.scheduled_item_id');
        $itemId === null ? $occurrences->expected() : $occurrences->where('scheduled_item_id', Str::lower($itemId));
        if (($direction = $this->validated('filter.direction')) !== null) {
            $occurrences->whereIn('scheduled_item_id', ScheduledItem::query()->where('direction', $direction)->select('id'));
        }
        if (($status = $this->validated('filter.status')) !== null) {
            $occurrences->whereIn('status', explode(',', $status));
        }
        foreach (['from' => '>=', 'to' => '<='] as $end => $operator) {
            if (($day = $this->validated("filter.due_on.{$end}")) !== null) {
                $occurrences->where('due_on', $operator, $day);
            }
        }

        return $occurrences->orderBy('due_on', $this->validated('sort') === '-due_on' ? 'desc' : 'asc');
    }
}
