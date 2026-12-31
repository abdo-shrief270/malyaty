<?php

namespace App\Modules\Onboarding;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

final class OnboardingServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // There is no workspace yet whose plan could count these, and every one costs money.
        RateLimiter::for('onboarding-interpret', function (Request $request): array {
            $user = (string) $request->user()?->getAuthIdentifier();

            return [Limit::perMinute(10)->by('onboarding-interpret:'.$user), Limit::perDay(40)->by('onboarding-interpret-day:'.$user)];
        });
    }
}
