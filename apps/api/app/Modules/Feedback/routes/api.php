<?php

use App\Modules\Feedback\Http\Controllers\AdminFeedbackController;
use App\Modules\Feedback\Http\Controllers\FeedbackController;
use Illuminate\Support\Facades\Route;

// A person writes for themselves, whichever workspace they are in: no X-Workspace-Id.
Route::middleware('auth:sanctum')->group(function (): void {
    Route::get('feedback', [FeedbackController::class, 'index']);
    Route::post('feedback', [FeedbackController::class, 'store']);
    Route::delete('feedback/{id}', [FeedbackController::class, 'destroy']);
    Route::post('feedback/{id}/vote', [FeedbackController::class, 'vote']);
    Route::delete('feedback/{id}/vote', [FeedbackController::class, 'unvote']);
});

Route::middleware(['auth:sanctum', 'admin'])->prefix('admin')->group(function (): void {
    Route::get('feedback', [AdminFeedbackController::class, 'index']);
    Route::get('feedback/summary', [AdminFeedbackController::class, 'summary']);
    Route::get('feedback/{id}', [AdminFeedbackController::class, 'show']);

    Route::middleware('two-factor.recent')->group(function (): void {
        Route::patch('feedback/{id}', [AdminFeedbackController::class, 'update']);
        Route::post('feedback/{id}/answer', [AdminFeedbackController::class, 'answer']);
    });
});
