<?php

use App\Modules\CostCenters\Http\Controllers\AssetLogController;
use App\Modules\CostCenters\Http\Controllers\AssetReminderController;
use App\Modules\CostCenters\Http\Controllers\CostCenterController;
use App\Modules\CostCenters\Http\Controllers\CostCenterSummaryController;
use Illuminate\Support\Facades\Route;

Route::middleware('tenant')->prefix('cost-centers')->group(function (): void {
    Route::get('/', [CostCenterController::class, 'index']);
    Route::post('/', [CostCenterController::class, 'store']);

    Route::whereUlid(['id', 'log', 'reminder'])->group(function (): void {
        Route::get('{id}', [CostCenterController::class, 'show']);
        Route::patch('{id}', [CostCenterController::class, 'update']);
        Route::delete('{id}', [CostCenterController::class, 'destroy']);
        Route::get('{id}/summary', CostCenterSummaryController::class);

        Route::get('{id}/logs', [AssetLogController::class, 'index']);
        Route::post('{id}/logs', [AssetLogController::class, 'store'])->middleware('idempotent');
        Route::patch('{id}/logs/{log}', [AssetLogController::class, 'update']);
        Route::delete('{id}/logs/{log}', [AssetLogController::class, 'destroy']);

        Route::get('{id}/reminders', [AssetReminderController::class, 'index']);
        Route::post('{id}/reminders', [AssetReminderController::class, 'store']);
        Route::patch('{id}/reminders/{reminder}', [AssetReminderController::class, 'update']);
        Route::delete('{id}/reminders/{reminder}', [AssetReminderController::class, 'destroy']);
        Route::post('{id}/reminders/{reminder}/done', [AssetReminderController::class, 'done']);
        Route::post('{id}/reminders/{reminder}/snooze', [AssetReminderController::class, 'snooze']);
    });
});
