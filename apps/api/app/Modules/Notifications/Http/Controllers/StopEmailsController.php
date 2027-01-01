<?php

namespace App\Modules\Notifications\Http\Controllers;

use App\Modules\Kernel\Support\WebLink;
use App\Modules\Notifications\Actions\StopEmails;
use App\Modules\Notifications\Support\StopLink;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The page behind the link that stops an email. Opening it only asks, because mail programs and virus scanners open links, too.
 * The button, and the one of the mail program itself, post.
 */
final class StopEmailsController
{
    public function ask(Request $request): Response
    {
        return StopLink::isGenuine($request) ? $this->page($request, 'ask', $request->query('kind')) : $this->page($request, 'invalid');
    }

    public function stop(Request $request, StopEmails $stop): Response
    {
        if (! StopLink::isGenuine($request)) {
            return $this->page($request, 'invalid');
        }
        $stop->handle((string) $request->query('workspace'), (string) $request->query('user'), (string) $request->query('kind'));

        return $this->page($request, 'done', $request->query('kind'));
    }

    /** @param  'ask'|'done'|'invalid'  $step */
    private function page(Request $request, string $step, mixed $kind = null): Response
    {
        $language = $request->query('lang') === 'en' ? 'en' : 'ar';
        $say = fn (string $key): string => (string) __("notifications::stop.{$key}", [], $language);

        return response()->view('notifications::stop', [
            'language' => $language,
            'title' => $say("{$step}.title"),
            'text' => $kind === null ? $say("{$step}.text") : $say("{$step}.{$kind}"),
            'asks' => $step === 'ask',
            'button' => $say('button'),
            'settings' => $say('settings'),
            'settingsUrl' => WebLink::to('/app/settings/notifications', $language),
        ], $step === 'invalid' ? 403 : 200, [
            'Cache-Control' => 'no-store',
            'Referrer-Policy' => 'no-referrer',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'",
        ]);
    }
}
