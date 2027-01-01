<?php

namespace App\Modules\Feedback\Http\Requests;

use App\Modules\Admin\Http\Requests\Concerns\ReadsListQuery;
use App\Modules\Feedback\Models\FeedbackItem;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The list of the panel, and its summary, which reads only whose messages it counts. */
final class ListFeedbackRequest extends FormRequest
{
    use ReadsListQuery;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'filter' => ['sometimes', 'array'],
            'filter.status' => ['sometimes', 'string', Rule::in(FeedbackItem::STATUSES)],
            'filter.kind' => ['sometimes', 'string', Rule::in(FeedbackItem::KINDS)],
            // A user who is not there has sent nothing.
            'filter.user_id' => ['sometimes', 'string', 'max:26', 'alpha_num:ascii'],
            'sort' => ['sometimes', 'string', Rule::in(['-created_at', 'created_at', '-votes'])],
        ];
    }

    /**
     * @return array{search: string|null, status: string|null, kind: string|null, user_id: string|null, sort: array{0: string, 1: 'asc'|'desc'}|null}
     */
    public function filters(): array
    {
        return ['search' => $this->search(), 'status' => $this->text('status'), 'kind' => $this->text('kind'), 'user_id' => $this->text('user_id'), 'sort' => $this->sort()];
    }
}
