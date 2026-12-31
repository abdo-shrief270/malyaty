<?php

namespace App\Modules\TimeTracking\Http\Requests;

use App\Modules\Projects\Http\Requests\SaveProjectRequest;
use App\Modules\Projects\Support\BillableWork;
use App\Modules\TimeTracking\Models\TimeEntry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

final class ListTimeEntriesRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $id = ['sometimes', 'nullable', 'bail', 'string', 'ulid'];
        $day = ['sometimes', 'nullable', ...SaveProjectRequest::DAY];
        $flag = ['sometimes', 'nullable', Rule::in(['true', 'false', '1', '0'])];

        return [
            'filter' => ['sometimes', 'nullable', 'array'],
            'filter.project_id' => $id,
            'filter.user_id' => $id,
            'filter.worked_on' => ['sometimes', 'nullable', 'array:from,to'],
            'filter.worked_on.from' => $day,
            'filter.worked_on.to' => $day,
            'filter.billable' => $flag,
            'filter.invoiced' => $flag,
        ];
    }

    /**
     * @return Builder<TimeEntry>
     */
    public function entries(BillableWork $work): Builder
    {
        $entries = TimeEntry::query();
        foreach (['project_id', 'user_id'] as $field) {
            if (($id = $this->validated("filter.{$field}")) !== null) {
                $entries->where($field, Str::lower($id));
            }
        }
        foreach (['from' => '>=', 'to' => '<='] as $end => $operator) {
            if (($day = $this->validated("filter.worked_on.{$end}")) !== null) {
                $entries->where('worked_on', $operator, $day);
            }
        }
        if (($billable = $this->flag('billable')) !== null) {
            $entries->billable($billable);
        }
        if (($invoiced = $this->flag('invoiced')) !== null) {
            $work->whereInvoiced($entries, 'time_entries.id', $invoiced);
        }

        return $entries;
    }

    private function flag(string $name): ?bool
    {
        $value = $this->validated("filter.{$name}");

        return $value === null ? null : in_array($value, ['true', '1'], true);
    }
}
