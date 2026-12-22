<?php

namespace App\Modules\Categories\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class SaveTagRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // Real text: no control characters, and nothing that is not UTF-8.
            'name' => ['required', 'bail', 'string', 'max:50', 'regex:/\A\P{Cc}+\z/u'],
        ];
    }
}
