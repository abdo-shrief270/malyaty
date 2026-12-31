<?php

namespace App\Modules\Scheduled\Http\Requests;

use App\Modules\Scheduled\Models\ScheduledItem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class ListScheduledItemsRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'filter' => ['sometimes', 'nullable', 'array'],
            'filter.direction' => ['sometimes', 'nullable', Rule::in([ScheduledItem::INFLOW, ScheduledItem::OUTFLOW])],
            'filter.status' => ['sometimes', 'nullable', Rule::in(ScheduledItem::STATUSES)],
        ];
    }

    /**
     * @param  Builder<ScheduledItem>  $items
     * @return Builder<ScheduledItem>
     */
    public function filter(Builder $items): Builder
    {
        foreach (['direction', 'status'] as $field) {
            if (($value = $this->validated("filter.{$field}")) !== null) {
                $items->where($field, $value);
            }
        }

        return $items;
    }
}
