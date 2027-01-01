<?php

namespace App\Modules\Calendar\Http\Controllers;

use App\Modules\Auth\Models\User;
use App\Modules\Calendar\Models\CalendarFeed;
use App\Modules\Calendar\Support\FeedAccess;
use App\Modules\Calendar\Support\FeedText;
use App\Modules\Kernel\Http\Errors\ApiException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Traits\Localizable;

/** The feed itself, for a calendar that sends nothing but the address. */
final class ReadFeedController
{
    use Localizable;

    public function __invoke(Request $request, #[\SensitiveParameter] string $token, FeedAccess $access, FeedText $text): Response
    {
        $calendar = $access->read($token, fn (CalendarFeed $feed, User $user): string => $this->withLocale($user->preferredLocale(), fn (): string => $text->of($feed)))
            ?? throw ApiException::notFound();

        $response = new Response($calendar, headers: ['Content-Type' => 'text/calendar; charset=utf-8', 'Cache-Control' => 'private, max-age=3600', 'Content-Disposition' => 'inline; filename="calendar.ics"']);
        $response->setEtag(hash('sha256', $calendar));
        $response->isNotModified($request);

        return $response;
    }
}
