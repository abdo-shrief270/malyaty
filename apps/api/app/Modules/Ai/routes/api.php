<?php

use App\Modules\Ai\Http\Controllers\AiConsentController;
use Illuminate\Support\Facades\Route;

// The user agrees for themselves, whichever workspace they are in.
Route::middleware('auth:sanctum')->group(function (): void {
    Route::get('me/ai', [AiConsentController::class, 'show']);
    Route::put('me/ai/consent', [AiConsentController::class, 'store']);
    Route::delete('me/ai/consent', [AiConsentController::class, 'destroy']);
});
