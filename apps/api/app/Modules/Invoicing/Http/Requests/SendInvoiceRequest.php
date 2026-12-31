<?php

namespace App\Modules\Invoicing\Http\Requests;

use App\Modules\Contacts\Http\Requests\SaveContactRequest;
use Illuminate\Foundation\Http\FormRequest;

final class SendInvoiceRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'to' => ['sometimes', 'nullable', 'bail', 'string', 'max:254', SaveContactRequest::LINE, 'email'],
            'message' => ['sometimes', 'nullable', 'bail', 'string', 'max:1000', SaveContactRequest::TEXT],
            'copy_me' => ['filled', 'boolean'],
        ];
    }
}
