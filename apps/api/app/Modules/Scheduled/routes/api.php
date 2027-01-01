<?php

use App\Modules\Scheduled\Http\Controllers\ScheduledItemController;
use App\Modules\Scheduled\Http\Controllers\ScheduledOccurrenceController;
use Illuminate\Support\Facades\Route;

Route::middleware('tenant')->group(function (): void {
    Route::get('scheduled-items', [ScheduledItemController::class, 'index']);
    Route::post('scheduled-items', [ScheduledItemController::class, 'store'])->middleware('idempotent');
    Route::post('scheduled-items/preview', [ScheduledItemController::class, 'preview']);
    Route::get('scheduled-items/{id}', [ScheduledItemController::class, 'show'])->whereUlid('id');
    Route::patch('scheduled-items/{id}', [ScheduledItemController::class, 'update'])->whereUlid('id');
    Route::delete('scheduled-items/{id}', [ScheduledItemController::class, 'destroy'])->whereUlid('id');
    Route::post('scheduled-items/{id}/pause', [ScheduledItemController::class, 'pause'])->whereUlid('id');
    Route::post('scheduled-items/{id}/resume', [ScheduledItemController::class, 'resume'])->whereUlid('id');
    Route::post('scheduled-items/{id}/early-settle', [ScheduledItemController::class, 'settle'])->whereUlid('id')->middleware('idempotent');

    Route::get('scheduled-occurrences', [ScheduledOccurrenceController::class, 'index']);
    Route::post('scheduled-occurrences/{id}/confirm', [ScheduledOccurrenceController::class, 'confirm'])->whereUlid('id')->middleware('idempotent');
    Route::post('scheduled-occurrences/{id}/skip', [ScheduledOccurrenceController::class, 'skip'])->whereUlid('id');
    Route::post('scheduled-occurrences/{id}/reopen', [ScheduledOccurrenceController::class, 'reopen'])->whereUlid('id');
});
