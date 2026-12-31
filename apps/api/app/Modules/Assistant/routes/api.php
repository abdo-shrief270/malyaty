<?php

use App\Modules\Assistant\Http\Controllers\ActionController;
use App\Modules\Assistant\Http\Controllers\ConversationController;
use App\Modules\Assistant\Http\Controllers\PhotoController;
use Illuminate\Support\Facades\Route;

Route::middleware('tenant')->group(function (): void {
    Route::get('assistant/conversations', [ConversationController::class, 'index']);
    Route::get('assistant/conversations/{id}', [ConversationController::class, 'show'])->whereUlid('id');
    Route::delete('assistant/conversations/{id}', [ConversationController::class, 'destroy'])->whereUlid('id');
    Route::get('assistant/messages/{id}/photo', PhotoController::class)->whereUlid('id');
    // `SendMessage` takes the Idempotency-Key itself.
    Route::middleware('throttle:assistant')->group(function (): void {
        Route::post('assistant/conversations', [ConversationController::class, 'store']);
        Route::post('assistant/conversations/{id}/messages', [ConversationController::class, 'send'])->whereUlid('id');
    });
    // A second tap finds it done: they need no idempotency key.
    Route::post('assistant/actions/{id}/confirm', [ActionController::class, 'confirm'])->whereUlid('id');
    Route::post('assistant/actions/{id}/dismiss', [ActionController::class, 'dismiss'])->whereUlid('id');
});
