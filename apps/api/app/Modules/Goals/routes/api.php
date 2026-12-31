<?php

use App\Modules\Goals\Http\Controllers\GoalContributionController;
use App\Modules\Goals\Http\Controllers\GoalController;
use Illuminate\Support\Facades\Route;

Route::middleware('tenant')->whereUlid(['id', 'contribution'])->group(function (): void {
    Route::get('goals', [GoalController::class, 'index']);
    Route::post('goals', [GoalController::class, 'store'])->middleware('idempotent');
    Route::get('goals/{id}', [GoalController::class, 'show']);
    Route::patch('goals/{id}', [GoalController::class, 'update']);
    Route::delete('goals/{id}', [GoalController::class, 'destroy']);

    Route::get('goals/{id}/contributions', [GoalContributionController::class, 'index']);
    Route::post('goals/{id}/contributions', [GoalContributionController::class, 'store'])->middleware('idempotent');
    Route::delete('goals/{id}/contributions/{contribution}', [GoalContributionController::class, 'destroy']);
});
