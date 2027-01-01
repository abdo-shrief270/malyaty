<?php

namespace App\Modules\Admin\Http\Requests;

use App\Modules\Admin\Http\Requests\Concerns\ValidatesPlan;
use App\Modules\Kernel\Support\TypedText;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class StorePlanRequest extends FormRequest
{
    use ValidatesPlan;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'key' => ['required', 'bail', 'string', 'max:64', 'regex:/^[a-z][a-z0-9_]*$/', Rule::unique('plans', 'key')],
            'name' => ['required', 'bail', 'string', 'max:100', TypedText::LINE],
            ...$this->planRules(),
        ];
    }
}
