<?php

namespace App\Modules\Admin\Http\Requests;

use App\Modules\Kernel\Support\TypedText;
use Illuminate\Foundation\Http\FormRequest;

final class ChangeUserNoteRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return ['note' => ['present', 'nullable', 'bail', 'string', 'max:2000', TypedText::LINES]];
    }

    public function note(): ?string
    {
        $note = $this->string('note')->trim()->toString();

        return $note === '' ? null : $note;
    }
}
