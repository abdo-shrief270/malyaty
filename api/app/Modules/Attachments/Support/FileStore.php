<?php

namespace App\Modules\Attachments\Support;

use App\Modules\Kernel\Http\Errors\ApiException;
use Illuminate\Http\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/** Where the files lie: `<directory>/<workspace id>/<40 random characters>.<ending>` on a private disk. */
final class FileStore
{
    /**
     * @return array{disk: string, path: string}
     *
     * @throws ApiException `503 service_unavailable` when the disk does not take the file
     */
    public function put(string $localPath, string $workspaceId, FileType $type): array
    {
        $disk = (string) config('attachments.disk');
        $folder = self::directory().'/'.$workspaceId;
        $name = Str::random(40).'.'.$type->extension();

        try {
            if (Storage::disk($disk)->putFileAs($folder, new File($localPath), $name) === false) {
                throw new RuntimeException("The disk [{$disk}] did not store an attachment.");
            }
        } catch (Throwable $e) {
            report($e);
            // Part of it may be there.
            $this->delete($disk, $folder.'/'.$name);

            throw ApiException::make(503, 'service_unavailable');
        }

        return ['disk' => $disk, 'path' => $folder.'/'.$name];
    }

    /**
     * Never fails: it runs when the database has already decided. A file that stays behind is reported and is found by
     * `attachments:prune-files`.
     */
    public function delete(string $disk, string $path): void
    {
        try {
            if (! Storage::disk($disk)->delete($path)) {
                throw new RuntimeException("The disk [{$disk}] did not delete the attachment file [{$path}].");
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    public static function directory(): string
    {
        return trim((string) config('attachments.directory'), '/');
    }
}
