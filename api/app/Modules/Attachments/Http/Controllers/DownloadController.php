<?php

namespace App\Modules\Attachments\Http\Controllers;

use App\Modules\Attachments\Models\Attachment;
use App\Modules\Attachments\Support\FileName;
use App\Modules\Attachments\Support\FileType;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Kernel\Tenancy\WorkspaceResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Sends the file behind a link from Support\DownloadLink. The `signed` middleware has checked the link, so its
 * workspace is the one the link was made for. The row is read again: a link to a deleted file, or into a closed
 * workspace, is dead at once.
 */
final class DownloadController
{
    public function __invoke(Request $request, string $id, WorkspaceContext $context, WorkspaceResolver $workspaces): StreamedResponse
    {
        $workspace = $workspaces->find($request->string('workspace')->toString()) ?? throw ApiException::notFound();
        $attachment = $context->runAs($workspace, fn () => Attachment::query()->find($id)) ?? throw ApiException::notFound();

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
