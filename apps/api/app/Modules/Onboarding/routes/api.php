<?php

use App\Modules\Onboarding\Http\Controllers\OnboardingController;
use Illuminate\Support\Facades\Route;

// Before there is a workspace: no workspace header.
Route::middleware('auth:sanctum')->group(function (): void {
    Route::post('onboarding/interpret', [OnboardingController::class, 'interpret'])->middleware('throttle:onboarding-interpret');
    Route::post('onboarding/complete', [OnboardingController::class, 'complete'])->middleware('idempotent');
});
