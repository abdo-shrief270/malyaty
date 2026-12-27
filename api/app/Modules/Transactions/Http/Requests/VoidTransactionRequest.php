<?php

namespace App\Modules\Transactions\Http\Requests;

use App\Modules\Transactions\Support\EntryInput;
use Illuminate\Foundation\Http\FormRequest;

final class VoidTransactionRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return ['reason' => ['required', 'bail', 'string', 'max:500', EntryInput::LINE]];
    }
}
