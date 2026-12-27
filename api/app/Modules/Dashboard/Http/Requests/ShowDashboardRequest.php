<?php

namespace App\Modules\Dashboard\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class ShowDashboardRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        // Which keys exist is not checked, only how a key looks: a client may know one before the API does.
        return ['keys' => ['sometimes', 'nullable', 'bail', 'string', 'max:2000', 'regex:/\A[A-Za-z0-9_.:-]+(,[A-Za-z0-9_.:-]+)*\z/']];
    }

    /**
     * @return list<string>|null null for all of them
     */
    public function widgetKeys(): ?array
    {
        $keys = $this->validated('keys');

        return is_string($keys) ? explode(',', $keys) : null;
    }
}
