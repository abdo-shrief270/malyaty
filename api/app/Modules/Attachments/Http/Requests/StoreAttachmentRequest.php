<?php

namespace App\Modules\Attachments\Http\Requests;

use App\Modules\Attachments\Models\Attachment;
use App\Modules\Attachments\Rules\AttachableFile;
use App\Modules\Attachments\Support\AttachableTypes;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;

final class StoreAttachmentRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(AttachableTypes $types): array
    {
        return [
            'file' => ['bail', 'required', 'file', new AttachableFile],
            'attachable_type' => ['bail', 'required', 'string', Rule::in($types->aliases())],
            'attachable_id' => ['required', 'string'],
            'kind' => ['bail', 'required', 'string', Rule::in(Attachment::KINDS)],
            // The bound keeps out years PostgreSQL has no date for.
            'expires_on' => ['bail', 'nullable', 'date_format:Y-m-d', 'after_or_equal:1900-01-01'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['attachable_type.in' => (string) __('attachments::validation.type_unknown')];
    }

    public function upload(): UploadedFile
    {
        /** @var UploadedFile $file the rules made sure of it */
        $file = $this->file('file');

        return $file;
    }

    public function expiresOn(): ?string
    {
        return $this->filled('expires_on') ? $this->string('expires_on')->toString() : null;
    }
}
