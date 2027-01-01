<?php

namespace App\Modules\Admin\Http\Requests;

use App\Modules\Kernel\Support\TypedText;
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
            'message.ar' => ['sometimes', 'nullable', 'bail', 'string', 'max:200', TypedText::LINE],
            'message.en' => ['sometimes', 'nullable', 'bail', 'string', 'max:200', TypedText::LINE],
        ];
    }

    /** @return array{ar: string|null, en: string|null} */
    public function message(): array
    {
        $text = array_map(fn (string $language): string => $this->string('message.'.$language)->trim()->toString(), ['ar' => 'ar', 'en' => 'en']);

        return ['ar' => $text['ar'] === '' ? null : $text['ar'], 'en' => $text['en'] === '' ? null : $text['en']];
    }
}
