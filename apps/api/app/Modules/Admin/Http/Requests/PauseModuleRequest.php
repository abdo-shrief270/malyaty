<?php

namespace App\Modules\Admin\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class PauseModuleRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'message' => ['sometimes', 'nullable', 'array:ar,en'],
            'message.ar' => ['sometimes', 'nullable', 'string', 'max:200'],
            'message.en' => ['sometimes', 'nullable', 'string', 'max:200'],
        ];
    }

    /** @return array{ar: string|null, en: string|null} */
    public function message(): array
    {
        $text = array_map(fn (string $language): string => $this->string('message.'.$language)->trim()->toString(), ['ar' => 'ar', 'en' => 'en']);

        return ['ar' => $text['ar'] === '' ? null : $text['ar'], 'en' => $text['en'] === '' ? null : $text['en']];
    }
}
