<?php

namespace App\Modules\Attachments\Support;

use XMLReader;
use ZipArchive;

/**
 * Tells a Word and an Excel file from other zip files, as Office itself does: by the types the package declares in
 * `[Content_Types].xml`. The names of the parts are up to the program that wrote it (Word for the web writes
 * `word/document2.xml`).
 *
 * The file comes from anybody, so little of it is unpacked and nothing it points at is loaded.
 */
final class OfficeFile
{
    private const string NAMESPACE = 'http://schemas.openxmlformats.org/package/2006/content-types';

    /** Lower case: types are compared without regard to case. Those of templates and macro files are others. */
    private const array MAIN_TYPES = [
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml' => FileType::Docx,
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml' => FileType::Xlsx,
    ];

    /** Room for thousands of sheets and pictures; an ordinary file needs a few kilobytes. */
    private const int MAX_XML_BYTES = 1024 * 1024;

    private const int MAX_PARTS = 20_000;

    public static function type(string $path): ?FileType
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            return null;
        }

        try {
            if ($zip->numFiles > self::MAX_PARTS || $zip->locateName('vbaProject.bin', ZipArchive::FL_NOCASE | ZipArchive::FL_NODIR) !== false) {
                return null;
            }

            // Unpacks one byte more than allowed at most, whatever size the file claims to have.
            $xml = $zip->getFromName('[Content_Types].xml', self::MAX_XML_BYTES + 1);

            return $xml === false || $xml === '' || strlen($xml) > self::MAX_XML_BYTES ? null : self::declared($xml, $zip);
        } finally {
            $zip->close();
        }
    }

    /** The one main type the package declares. Null when there is none, when it has macros, and when the XML is broken. */
    private static function declared(string $xml, ZipArchive $zip): ?FileType
    {
        $errors = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $reader = XMLReader::fromString($xml, null, LIBXML_NONET);
        $found = [];

        try {
            while ($reader->read()) {
                // The format has no DTD. Refused before any entity in it can be used.
                if ($reader->nodeType === XMLReader::DOC_TYPE) {
                    return null;
                }
                if ($reader->nodeType !== XMLReader::ELEMENT || $reader->namespaceURI !== self::NAMESPACE || ! in_array($reader->localName, ['Default', 'Override'], true)) {
                    continue;
                }

                $declared = strtolower(trim((string) $reader->getAttribute('ContentType')));
                if (str_contains($declared, 'macro') || str_contains($declared, 'vba')) {
                    return null;
                }
                $type = self::MAIN_TYPES[$declared] ?? null;
                // An Override names its part, which has to be there. A Default is for every part with an ending.
                if ($type !== null && ($reader->localName === 'Default' || self::has($zip, (string) $reader->getAttribute('PartName')))) {
                    $found[$type->value] = $type;
                }
            }

            // read() also stops at an error, and what came before it does not count then.
            return libxml_get_last_error() === false && count($found) === 1 ? array_first($found) : null;
        } finally {
            $reader->close();
            libxml_clear_errors();
            libxml_use_internal_errors($errors);
        }
    }

    private static function has(ZipArchive $zip, string $part): bool
    {
        return $zip->locateName(ltrim($part, '/'), ZipArchive::FL_NOCASE) !== false;
    }
}
