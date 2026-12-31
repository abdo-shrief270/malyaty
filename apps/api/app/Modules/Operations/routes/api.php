<?php

use App\Modules\Operations\Http\Controllers\FailedTaskController;
use App\Modules\Operations\Http\Controllers\SystemController;
use Illuminate\Support\Facades\Route;

// The panel's (Admin\routes\api.php says who gets in).
Route::middleware(['auth:sanctum', 'admin'])->prefix('admin/system')->group(function (): void {
    Route::get('/', [SystemController::class, 'show']);
    Route::get('failed-tasks', [FailedTaskController::class, 'index']);

    Route::middleware('two-factor.recent')->group(function (): void {
        Route::post('failed-tasks/retry', [FailedTaskController::class, 'retryAll']);
        Route::post('failed-tasks/{id}/retry', [FailedTaskController::class, 'retry']);
        Route::delete('failed-tasks/{id}', [FailedTaskController::class, 'destroy']);
    });
});
