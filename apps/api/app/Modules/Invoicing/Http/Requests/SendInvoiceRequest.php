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
            // Whether a mail can go there is looked at in the Action, for the address of the client too.
            'to' => ['sometimes', 'nullable', 'bail', 'string', 'max:254', SaveContactRequest::LINE],
            'message' => ['sometimes', 'nullable', 'bail', 'string', 'max:1000', SaveContactRequest::TEXT],
            'copy_me' => ['filled', 'boolean'],
        ];
    }
}
