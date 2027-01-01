<?php

namespace App\Modules\Admin\Http\Requests;

use App\Modules\Entitlements\Models\Plan;
use App\Modules\Kernel\Support\TypedText;
use Illuminate\Foundation\Http\FormRequest;

final class GiveAllowanceRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'amount' => ['required', 'integer', 'min:1', 'max:'.Plan::HIGHEST_LIMIT],
            // Whether that day has passed depends on the workspace's timezone: the action says.
            'until' => ['present', 'nullable', 'date_format:Y-m-d'],
            'reason' => ['required', 'bail', 'string', 'max:200', TypedText::LINE],
        ];
    }
}
