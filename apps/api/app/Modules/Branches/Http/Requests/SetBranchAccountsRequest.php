<?php

namespace App\Modules\Branches\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;

final class SetBranchAccountsRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // Can be empty.
            'account_ids' => ['present', 'bail', 'array', 'list', 'max:500'],
            'account_ids.*' => ['bail', 'string', 'ulid'],
        ];
    }

    /**
     * @return list<string>
     */
    public function accountIds(): array
    {
        return array_values(array_map(Str::lower(...), $this->validated('account_ids')));
    }
}
