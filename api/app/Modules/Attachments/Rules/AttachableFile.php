<?php

namespace App\Modules\Attachments\Rules;

use App\Modules\Attachments\Support\FileInspector;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Number;
use SplFileInfo;

/** A file of an accepted type (FileInspector) and size (`attachments.max_bytes`). */
final class AttachableFile implements ValidationRule
{
    /**
     * @param  Closure(string): mixed  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        // Anything else is refused by the `file` rule before this one.
        $problem = $value instanceof UploadedFile ? self::problem($value, $value->getClientOriginalName()) : null;

        if ($problem !== null) {
            $fail($problem);
        }
    }

    /** What keeps this file from being attached, as a sentence for the user. Null when nothing does. */
    public static function problem(SplFileInfo $file, string $name): ?string
    {
        $max = (int) config('attachments.max_bytes');

        return match (true) {
            $file->getSize() === 0 => (string) __('attachments::validation.file_empty'),
            $file->getSize() > $max => (string) __('attachments::validation.file_too_large', ['max' => Number::trim(round($max / 1048576, 1))]),
            app(FileInspector::class)->type($file->getPathname(), $name) === null => (string) __('attachments::validation.file_type'),
            default => null,
        };
    }
}
