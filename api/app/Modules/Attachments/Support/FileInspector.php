<?php

namespace App\Modules\Attachments\Support;

use finfo;
use ZipArchive;

/** Reads what a file is from its content. What the client says about it is not asked, with one harmless exception. */
final class FileInspector
{
    /**
     * @param  string  $name  the original name. It only tells a CSV from plain text, which the content cannot.
     * @return FileType|null null when the file is not one that can be attached
     */
    public function type(string $path, string $name): ?FileType
    {
        $detected = (string) (new finfo(FILEINFO_MIME_TYPE))->file($path);

        return match ($detected) {
            'text/plain', 'text/csv', 'application/csv' => strtolower(pathinfo($name, PATHINFO_EXTENSION)) === 'csv' ? FileType::Csv : FileType::Text,
            // How exactly an office file is detected depends on the order of the parts inside.
            'application/zip', 'application/octet-stream', FileType::Docx->value, FileType::Xlsx->value => $this->office($path),
            default => FileType::tryFrom($detected),
        };
    }

    private function office(string $path): ?FileType
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            return null;
        }

        try {
            $has = fn (string $part): bool => $zip->locateName($part) !== false;

            return match (true) {
                ! $has('[Content_Types].xml') => null,
                // Macros: a renamed .docm or .xlsm.
                $has('word/vbaProject.bin'), $has('xl/vbaProject.bin') => null,
                $has('word/document.xml') => FileType::Docx,
                $has('xl/workbook.xml') => FileType::Xlsx,
                default => null,
            };
        } finally {
            $zip->close();
        }
    }
}
