<?php

namespace App\Modules\Attachments\Support;

use App\Modules\Attachments\Models\Attachment;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\URL;

/**
 * A signed, short-lived address of the file, which works without the web app's cookie and the phone's token. It names
 * the workspace, since the request it opens has no workspace header; the signature covers that name.
 *
 * It points at this module's own route for every disk. The framework's route for a local disk guesses the type from
 * the content again, shows the file inside the page and sends no `nosniff`; and a bucket's own link sends no `nosniff`
 * either and outlives the row.
 *
 * Only the path is signed, so the link holds behind a proxy that ends TLS.
 */
final class DownloadLink
{
    /**
     * @return array{url: string, expires_at: Carbon}
     */
    public static function to(Attachment $attachment): array
    {
        $expiresAt = Carbon::now()->addMinutes((int) config('attachments.link_minutes'))->startOfSecond();
        $path = URL::temporarySignedRoute('attachments.download', $expiresAt, [
            'id' => $attachment->id,
            'workspace' => $attachment->workspace_id,
        ], absolute: false);

        return ['url' => url($path), 'expires_at' => $expiresAt];
    }
}
