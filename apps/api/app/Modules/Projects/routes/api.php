<?php

use App\Modules\Projects\Http\Controllers\MilestoneController;
use App\Modules\Projects\Http\Controllers\ProfitabilityController;
use App\Modules\Projects\Http\Controllers\ProjectController;
use Illuminate\Support\Facades\Route;

Route::middleware('tenant')->prefix('projects')->group(function (): void {
    Route::get('/', [ProjectController::class, 'index']);
    Route::post('/', [ProjectController::class, 'store']);
    Route::get('profitability', [ProfitabilityController::class, 'index']);

    Route::whereUlid(['id', 'milestone'])->group(function (): void {
        Route::get('{id}', [ProjectController::class, 'show']);
        Route::patch('{id}', [ProjectController::class, 'update']);
        Route::delete('{id}', [ProjectController::class, 'destroy']);
        Route::get('{id}/profitability', [ProfitabilityController::class, 'show']);

        Route::post('{id}/milestones', [MilestoneController::class, 'store']);
        Route::patch('{id}/milestones/{milestone}', [MilestoneController::class, 'update']);
        Route::delete('{id}/milestones/{milestone}', [MilestoneController::class, 'destroy']);
        Route::post('{id}/milestones/{milestone}/due', [MilestoneController::class, 'due'])->middleware('idempotent');
        Route::post('{id}/milestones/{milestone}/undo', [MilestoneController::class, 'undo']);
    });
});
