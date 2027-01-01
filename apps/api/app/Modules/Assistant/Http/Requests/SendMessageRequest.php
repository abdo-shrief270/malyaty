<?php

namespace App\Modules\Assistant\Http\Requests;

use App\Modules\Attachments\Support\FileInspector;
use App\Modules\Attachments\Support\FileType;
use App\Modules\Kernel\Http\Errors\ApiException;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

final class SendMessageRequest extends FormRequest
{
    private const int MAX_PHOTO_MB = 5;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // A photo says enough by itself.
            'text' => ['nullable', 'required_without:photo', 'string', 'max:2000'],
            'photo' => ['bail', 'sometimes', 'file', self::checkPhoto(...)],
        ];
    }

    /** What the client says about the file is not asked. */
    private static function checkPhoto(string $attribute, UploadedFile $photo, Closure $fail): void
    {
        if ($photo->getSize() > self::MAX_PHOTO_MB * 1024 * 1024) {
            $fail((string) __('assistant::validation.photo_size', ['max' => self::MAX_PHOTO_MB]));
        } elseif (! in_array(app(FileInspector::class)->type($photo->getPathname(), ''), [FileType::Jpeg, FileType::Png, FileType::Webp], true)) {
            $fail((string) __('assistant::validation.photo_unreadable'));
        }
    }

    public function photo(): ?UploadedFile
    {
        $photo = $this->file('photo');

        return $photo instanceof UploadedFile ? $photo : null;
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
