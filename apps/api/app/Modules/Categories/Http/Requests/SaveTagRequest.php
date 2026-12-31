<?php

namespace App\Modules\Categories\Http\Requests;

use App\Modules\Categories\Models\Tag;
use Illuminate\Foundation\Http\FormRequest;

final class SaveTagRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // Real text: no control characters, and nothing that is not UTF-8. The Action refuses a name of marks alone.
            'name' => ['required', 'bail', 'string', 'max:'.Tag::MAX_LENGTH, 'regex:/\A\P{Cc}+\z/u'],
        ];
    }
}
