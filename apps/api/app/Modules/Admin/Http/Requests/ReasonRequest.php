<?php

namespace App\Modules\Admin\Http\Requests;

use App\Modules\Kernel\Support\TypedText;
use Illuminate\Foundation\Http\FormRequest;

/** For the changes that are only made with a reason, which goes to the audit log. */
final class ReasonRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return ['reason' => ['required', 'bail', 'string', 'min:3', 'max:500', TypedText::LINES]];
    }

    public function reason(): string
    {
        return $this->string('reason')->trim()->toString();
    }
}
