<?php

use App\Modules\Kernel\Http\Controllers\ReadinessController;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Http\Errors\ErrorResponse;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        // Like /up without any middleware: a session would need the cache that this address reports on.
        then: fn () => Route::get('/ready', ReadinessController::class),
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Behind Caddy (infra/deploy): trust X-Forwarded-* only from the proxies listed in TRUSTED_PROXIES
        // (comma-separated addresses or ranges), so rate limits and secure cookies see the real client.
        $proxies = array_values(array_filter(array_map('trim', explode(',', (string) env('TRUSTED_PROXIES', '')))));

        if ($proxies !== []) {
            $middleware->trustProxies(at: $proxies);
        }

        // There is no sign-in page to send anybody to: a request without a session or token is a 401, also when it does
        // not say that it accepts JSON.
        $middleware->redirectGuestsTo(fn () => null);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // A refusal the API answers on purpose is not a fault: only a 5xx belongs in the log.
        $exceptions->dontReportWhen(fn (Throwable $e): bool => $e instanceof ApiException && $e->status < 500);

        // Every error of an API request leaves in the one error format (docs/03-api.md).
        $exceptions->render(
            fn (Throwable $e, Request $request) => $request->is('api/*') ? ErrorResponse::from($e, (bool) config('app.debug')) : null,
        );
    })->create();
