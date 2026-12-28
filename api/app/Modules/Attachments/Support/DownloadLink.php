<?php

namespace App\Modules\Attachments\Support;

use App\Modules\Attachments\Models\Attachment;
use App\Modules\Auth\Actions\CompleteSignIn;
use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Activity\ImpersonationContext;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\URL;
use LogicException;

/**
 * A signed, short-lived address of the file, which works without the web app's cookie and the phone's token. It names
 * the workspace and the member it was made for, since the request it opens has neither; the signature covers both.
 * Support\DownloadAccess asks again, when the link is opened, whether that member may see the file.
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
     * A link for the acting member of the bound workspace, who may see the attachment.
     *
     * @return array{url: string, expires_at: Carbon}
     */
    public static function to(Attachment $attachment): array
    {
        $expiresAt = Carbon::now()->addMinutes((int) config('attachments.link_minutes'))->startOfSecond();
        $path = URL::temporarySignedRoute('attachments.download', $expiresAt, [
            'id' => $attachment->id,
            'workspace' => $attachment->workspace_id,
            'user' => app(WorkspaceContext::class)->userId() ?? throw new LogicException('A download link is made for a member, and nobody acts here.'),
            ...self::supportSession(),
        ], absolute: false);

        return ['url' => url($path), 'expires_at' => $expiresAt];
    }

    /**
     * While a super-admin acts as the member, the link also names the device row of that session. The row is signed out
     * when the impersonation ends, and the link ends with it.
     *
     * @return array{device?: string}
     */
    private static function supportSession(): array
    {
        if (app(ImpersonationContext::class)->impersonationId() === null) {
            return [];
        }
        $user = request()->user();
        $device = $user instanceof User ? CompleteSignIn::currentDevice(request(), $user) : null;

        // Without a session to follow (a job of such a request), the link opens nothing.
        return ['device' => $device->id ?? 'none'];
    }
}
