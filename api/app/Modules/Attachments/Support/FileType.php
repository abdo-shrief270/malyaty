<?php

namespace App\Modules\Attachments\Support;

/**
 * The files that can be attached, by the type they are stored and served with. Nothing a browser runs (HTML, SVG) is
 * among them.
 */
enum FileType: string
{
    case Jpeg = 'image/jpeg';
    case Png = 'image/png';
    case Webp = 'image/webp';
    case Heic = 'image/heic';
    case Heif = 'image/heif';
    case Pdf = 'application/pdf';
    case Docx = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
    case Xlsx = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
    case Csv = 'text/csv';
    case Text = 'text/plain';

    /**
     * The endings a name of this type may have, the usual one first.
     *
     * @return non-empty-list<string>
     */
    public function extensions(): array
    {
        return match ($this) {
            self::Jpeg => ['jpg', 'jpeg'],
            self::Png => ['png'],
            self::Webp => ['webp'],
            self::Heic => ['heic', 'heif'],
            self::Heif => ['heif', 'heic'],
            self::Pdf => ['pdf'],
            self::Docx => ['docx'],
            self::Xlsx => ['xlsx'],
            self::Csv => ['csv'],
            self::Text => ['txt'],
        };
    }

    public function extension(): string
    {
        return $this->extensions()[0];
    }
}
