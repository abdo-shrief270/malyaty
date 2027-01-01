<?php

namespace App\Modules\Admin\Http\Requests;

use App\Modules\Admin\Http\Requests\Concerns\ValidatesPlan;
use App\Modules\Kernel\Support\TypedText;
use Illuminate\Foundation\Http\FormRequest;

final class UpdatePlanRequest extends FormRequest
{
    use ValidatesPlan;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // Subscriptions, the activity log and the audit log name a plan by its key.
            'key' => ['prohibited'],
            'name' => ['sometimes', 'required', 'bail', 'string', 'max:100', TypedText::LINE],
            ...$this->planRules(),
        ];
    }
}
