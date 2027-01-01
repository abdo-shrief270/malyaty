<?php

namespace App\Modules\Assistant\Http\Controllers;

use App\Modules\Assistant\Models\Photo;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

/** The photo of a message of the member's own. Any other is not found, whatever the role. */
final class PhotoController
{
    public function __invoke(string $id, WorkspaceContext $context): Response
    {
        $context->authorize('assistant.view');
        $photo = Photo::query()->of((string) $context->userId())->findOrFail(Str::lower($id));

        return response($photo->bytes, 200, [
            'Content-Type' => $photo->mime,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
