<?php

namespace App\Modules\Assistant\Http\Requests;

use App\Modules\Assistant\Actions\ReportAnswer;
use App\Modules\Kernel\Support\TypedText;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class ReportRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'message_id' => ['required_without:month', 'prohibits:month', 'bail', 'string', 'ulid'],
            'month' => ['required_without:message_id', 'bail', 'string', 'date_format:Y-m'],
            'reason' => ['required', 'string', Rule::in(ReportAnswer::REASONS)],
            'note' => ['sometimes', 'nullable', 'bail', 'string', 'max:'.ReportAnswer::NOTE_MAX, TypedText::TEXT],
        ];
    }
}
