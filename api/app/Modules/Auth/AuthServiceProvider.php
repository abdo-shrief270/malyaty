<?php

namespace App\Modules\Auth;

use App\Modules\Auth\Http\Middleware\RequireRecentTwoFactor;
use App\Modules\Auth\Http\Middleware\TrackDevice;
use App\Modules\Auth\Models\User;
use App\Modules\Auth\Support\RememberedUserProvider;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;

final class AuthServiceProvider extends ServiceProvider
{
    public function boot(Router $router): void
    {
        Auth::provider(RememberedUserProvider::DRIVER, fn (Application $app, array $config) => new RememberedUserProvider($app->make('hash'), $config['model']));

        $kernel = $this->app->make(HttpKernel::class);

        // The web app signs in with a cookie session on the same site; everything else sends a bearer token.
        $kernel->prependMiddlewareToGroup('api', EnsureFrontendRequestsAreStateful::class);

        // Runs right after authentication on every API route, whichever module the route belongs to.
        $kernel->appendMiddlewareToGroup('api', TrackDevice::class);
        $kernel->addToMiddlewarePriorityAfter(AuthenticatesRequests::class, TrackDevice::class);

        // Every API route, after authentication: a script that runs wild slows itself down, not everybody else.
        $kernel->appendMiddlewareToGroup('api', ThrottleRequests::using('api'));

        $router->aliasMiddleware('two-factor.recent', RequireRecentTwoFactor::class);
        $kernel->addToMiddlewarePriorityAfter(TrackDevice::class, RequireRecentTwoFactor::class);

        $this->configureRateLimits();
    }

    /**
     * Sign-in is limited per account and address, so guessing one password is slow and one address cannot lock
     * everybody out. The other public auth routes share a wider limit per address.
     */
    private function configureRateLimits(): void
    {
        RateLimiter::for('auth-login', function (Request $request): array {
            $email = is_string($request->input('email')) ? mb_strtolower(trim($request->input('email'))) : '';

            return [
                Limit::perMinute(5)->by('auth-login:'.hash('sha256', $email).'|'.$request->ip()),
                Limit::perMinute(30)->by('auth-login:'.$request->ip()),
                // From many addresses at once.
                Limit::perHour(100)->by('auth-login:'.hash('sha256', $email)),
            ];
        });

        // Per route and address, so somebody who asks for a reset link ten times can still register. For somebody who is
        // signed in also per user: with a stolen session, more addresses do not give more guesses at a code or password.
        RateLimiter::for('auth', function (Request $request): array {
            $route = (string) $request->route()?->uri();
            $user = Auth::guard('sanctum')->user();

            return [
                Limit::perMinute(10)->by('auth:'.$route.'|'.$request->ip()),
                ...($user instanceof User ? [Limit::perHour(60)->by('auth-user:'.$route.'|'.$user->id)] : []),
            ];
        });

        // Far above what a person does. A guest is counted per address, and many people can share one.
        RateLimiter::for('api', function (Request $request): Limit {
            $user = Auth::guard('sanctum')->user();

            return Limit::perMinute((int) config('product.requests_per_minute'))->by('api:'.($user instanceof User ? $user->id : $request->ip()));
        });

        // These send an email to an address somebody typed. Nobody's inbox is flooded, and one visitor cannot use up what the
        // email provider allows in a day. Many people can share one address.
        RateLimiter::for('auth-register', fn (Request $request): array => [
            Limit::perMinute(10)->by('auth-register:'.$request->ip()),
            Limit::perHour(30)->by('auth-register-hour:'.$request->ip()),
        ]);

        RateLimiter::for('auth-forgot', fn (Request $request): array => [
            Limit::perMinute(10)->by('auth-forgot:'.$request->ip()),
            Limit::perHour(30)->by('auth-forgot-hour:'.$request->ip()),
            Limit::perHour(5)->by('auth-forgot-email:'.hash('sha256', is_string($request->input('email')) ? mb_strtolower(trim($request->input('email'))) : '')),
        ]);

        RateLimiter::for('auth-email', function (Request $request): Limit {
            $user = $request->user();

            return Limit::perHour(6)->by('auth-email:'.($user instanceof User ? $user->id : $request->ip()));
        });
    }
}
