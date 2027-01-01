<?php

namespace App\Modules\Assistant\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class ConfirmActionRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return ['revision' => ['required', 'integer', 'min:1']];
    }

    /** That of the card on the screen. */
    public function revision(): int
    {
        return (int) $this->validated('revision');
    }
}
