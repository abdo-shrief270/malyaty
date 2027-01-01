<?php

namespace App\Modules\Branches\Http\Requests;

use App\Modules\Contacts\Http\Requests\SaveContactRequest;
use Illuminate\Foundation\Http\FormRequest;

/** For adding and for changing a branch. */
final class SaveBranchRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $isNew = $this->isMethod('POST');

        return [
            'name' => [$isNew ? 'required' : 'filled', 'bail', 'string', 'max:150', SaveContactRequest::LINE],
            'code' => ['sometimes', 'nullable', 'bail', 'string', 'max:20', SaveContactRequest::LINE],
            'is_archived' => $isNew ? ['prohibited'] : ['filled', 'boolean:strict'],
        ];
    }
}
