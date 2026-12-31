<?php

namespace App\Modules\Feedback\Http\Requests;

use App\Modules\Feedback\Models\FeedbackItem;
use App\Modules\Feedback\Support\TypedText;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

final class SendFeedbackRequest extends FormRequest
{
    /** A title is one line. */
    protected function prepareForValidation(): void
    {
        $title = $this->input('title');
        if (is_string($title) && mb_check_encoding($title, 'UTF-8')) {
            $this->merge(['title' => Str::squish($title)]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'kind' => ['required', 'string', Rule::in(FeedbackItem::KINDS)],
            'title' => ['required', 'bail', 'string', 'min:3', 'max:120', TypedText::LINE],
            'body' => ['sometimes', 'nullable', 'bail', 'string', 'max:2000', TypedText::TEXT],
            // As the app has it, with its query: what is kept is shorter (Support\AppPage).
            'page' => ['sometimes', 'nullable', 'string', 'starts_with:/', 'max:2000'],
            'workspace_id' => ['sometimes', 'nullable', 'string', 'ulid'],
        ];
    }
}
