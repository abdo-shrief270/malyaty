<?php

namespace App\Modules\AccountData\Support;

use Illuminate\Support\Facades\Storage;
use RuntimeException;

/** Removes files for good. Unlike Attachments\Support\FileStore it fails loudly: the purge then tries again the next day. */
final class StoredFiles
{
    public static function delete(string $disk, string $path): void
    {
        $storage = Storage::disk($disk);
        if ($storage->exists($path) && ! $storage->delete($path)) {
            throw new RuntimeException("The disk [{$disk}] did not delete a file.");
        }
    }

    public static function deleteFolder(string $disk, string $folder): void
    {
        $storage = Storage::disk($disk);
        if ($storage->directoryExists($folder) && ! $storage->deleteDirectory($folder)) {
            throw new RuntimeException("The disk [{$disk}] did not delete a folder.");
        }
    }
}
