<?php

namespace App\Modules\Attachments\Http\Controllers;

use App\Modules\Attachments\Support\DownloadAccess;
use App\Modules\Attachments\Support\FileName;
use App\Modules\Attachments\Support\FileType;
use App\Modules\Kernel\Http\Errors\ApiException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Sends the file behind a link from Support\DownloadLink. The `signed` middleware has checked the link itself;
 * Support\DownloadAccess checks that the member it was made for may still see the file.
 */
final class DownloadController
{
    public function __invoke(Request $request, string $id, DownloadAccess $access): StreamedResponse
    {
        $attachment = $access->attachment($request, $id) ?? throw ApiException::notFound();

        $type = FileType::from($attachment->mime);
        $disk = Storage::disk($attachment->disk);
        if (! $disk->exists($attachment->path)) {
            report(new \RuntimeException("The file of attachment [{$attachment->id}] is missing on the disk [{$attachment->disk}]."));

            throw ApiException::notFound();
        }

        return $disk->response($attachment->path, null, [
            'Content-Type' => $type->value,
            'Content-Length' => (string) $attachment->size,
            'Content-Disposition' => HeaderUtils::makeDisposition(
                HeaderUtils::DISPOSITION_ATTACHMENT,
                FileName::forDownload($attachment->original_name, $type),
                // For clients that cannot read the real name.
                'attachment.'.$type->extension(),
            ),
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Referrer-Policy' => 'no-referrer',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
