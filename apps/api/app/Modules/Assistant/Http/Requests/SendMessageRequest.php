<?php

namespace App\Modules\Assistant\Http\Requests;

use App\Modules\Kernel\Http\Errors\ApiException;
use Illuminate\Foundation\Http\FormRequest;

final class SendMessageRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return ['text' => ['required', 'string', 'max:2000']];
    }

    public function key(): ?string
    {
        $key = $this->header('Idempotency-Key');
        if ($key !== null && ($key === '' || strlen($key) > 255)) {
            throw ApiException::unprocessable('validation_failed', details: ['fields' => ['Idempotency-Key' => [__('kernel::validation.idempotency_key')]]]);
        }

        return $key;
    }
}
