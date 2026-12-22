<?php

namespace App\Modules\Attachments\Support;

use Illuminate\Support\Str;

/** The name a file came with. It is shown and offered when saving, and never becomes part of a path on our side. */
final class FileName
{
    private const int MAX = 255;

    /**
     * Without folders, control characters and the invisible characters that turn the reading direction around (they
     * make `exe.fdp` out of `pdf.exe`). Letters of every language stay.
     */
    public static function clean(string $name): string
    {
        $name = mb_scrub($name, 'UTF-8');
        $name = Str::afterLast(str_replace('\\', '/', $name), '/');
        $name = (string) preg_replace('/[\p{Cc}\p{Zl}\p{Zp}\x{200E}\x{200F}\x{061C}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FEFF}]/u', '', $name);
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));

        if (trim($name, '. ') === '') {
            return 'file';
        }
        if (mb_strlen($name) <= self::MAX) {
            return $name;
        }

        // Shortened in the middle, so the ending stays.
        $extension = pathinfo($name, PATHINFO_EXTENSION);
        $ending = $extension !== '' && mb_strlen($extension) <= 10 ? '.'.$extension : '';

        return mb_substr($name, 0, self::MAX - mb_strlen($ending)).$ending;
    }

    /**
     * The name to save it under. It ends as the file's real type does, because that is what the computer it is saved
     * on goes by: text that came as `page.html` is saved as `page.html.txt`.
     */
    public static function forDownload(string $name, FileType $type): string
    {
        return in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), $type->extensions(), true)
            ? $name
            : $name.'.'.$type->extension();
    }
}
