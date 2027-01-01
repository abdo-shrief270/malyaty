<?php

use App\Modules\Ai\Http\Controllers\AdminAiController;
use App\Modules\Ai\Http\Controllers\AiConsentController;
use Illuminate\Support\Facades\Route;

// The user agrees for themselves, whichever workspace they are in.
Route::middleware('auth:sanctum')->group(function (): void {
    Route::get('me/ai', [AiConsentController::class, 'show']);
    Route::put('me/ai/consent', [AiConsentController::class, 'store']);
    Route::delete('me/ai/consent', [AiConsentController::class, 'destroy']);
});

// The super-admin panel (Admin\Http\Middleware\EnsureSuperAdmin).
Route::middleware(['auth:sanctum', 'admin'])->prefix('admin')->group(function (): void {
    Route::get('ai', [AdminAiController::class, 'show']);
    Route::get('users/{id}/ai', [AdminAiController::class, 'user']);
    Route::patch('ai/settings', [AdminAiController::class, 'update'])->middleware('two-factor.recent');
});
