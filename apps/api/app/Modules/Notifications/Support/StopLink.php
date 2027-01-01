<?php

namespace App\Modules\Notifications\Support;

use App\Modules\Notifications\Models\NotificationPreference;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;

/**
 * The link in an email that stops this kind of email for the one who got it, without signing in. The signature covers the
 * person, the workspace and the kind, so it stops nothing else. It does not expire: old emails are still read.
 */
final class StopLink
{
    public const string DAILY = 'daily';

    public const string WEEKLY = 'weekly';

    public const string MONTHLY = 'monthly';

    public const array KINDS = [self::DAILY, self::WEEKLY, self::MONTHLY];

    public static function to(string $workspaceId, string $userId, string $kind, string $language): string
    {
        // Only the path is signed, so the link holds behind a proxy that ends TLS.
        return url(URL::signedRoute('notifications.stop', ['workspace' => $workspaceId, 'user' => $userId, 'kind' => $kind, 'lang' => $language], absolute: false));
    }

    public static function isGenuine(Request $request): bool
    {
        return URL::hasValidSignature($request, absolute: false);
    }

    /** The row of the preferences that is about a kind. */
    public static function preference(string $kind): string
    {
        return match ($kind) {
            self::WEEKLY => NotificationPreference::WEEKLY,
            self::MONTHLY => NotificationPreference::MONTHLY,
            default => NotificationPreference::DAILY,
        };
    }
}
