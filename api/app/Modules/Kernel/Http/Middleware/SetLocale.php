<?php

namespace App\Modules\Kernel\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Messages follow `Accept-Language` (docs/01-architecture.md §18): `ar` or `en`, otherwise the application default.
 */
final class SetLocale
{
    public const array LOCALES = ['ar', 'en'];

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $locale = $request->headers->has('Accept-Language') ? $request->getPreferredLanguage(self::LOCALES) : null;

        // Set on every request, so a long-lived worker never answers in the language of the request before.
        app()->setLocale(in_array($locale, self::LOCALES, true) ? $locale : (string) config('kernel.default_locale'));

        return $next($request);
    }
}
