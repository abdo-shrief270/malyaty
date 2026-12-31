<?php

namespace App\Modules\Feedback\Http\Requests;

use App\Modules\Feedback\Models\FeedbackItem;
use App\Modules\Feedback\Support\TypedText;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class UpdateFeedbackRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'status' => ['sometimes', 'required', 'string', Rule::in(FeedbackItem::STATUSES)],
            'is_public' => ['sometimes', 'required', 'boolean'],
            'admin_note' => ['sometimes', 'nullable', 'bail', 'string', 'max:2000', TypedText::TEXT],
        ];
    }
}
