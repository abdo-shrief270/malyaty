<?php

use App\Modules\Planning\Http\Controllers\DebtPlanController;
use App\Modules\Planning\Http\Controllers\ScenarioController;
use Illuminate\Support\Facades\Route;

Route::middleware('tenant')->whereUlid('id')->group(function (): void {
    Route::get('debt-plan', DebtPlanController::class);
    Route::get('scenarios', [ScenarioController::class, 'index']);
    Route::post('scenarios', [ScenarioController::class, 'store'])->middleware('idempotent');
    Route::post('scenarios/preview', [ScenarioController::class, 'preview']);
    Route::get('scenarios/{id}', [ScenarioController::class, 'show']);
    Route::patch('scenarios/{id}', [ScenarioController::class, 'update']);
    Route::delete('scenarios/{id}', [ScenarioController::class, 'destroy']);
    Route::get('scenarios/{id}/forecast', [ScenarioController::class, 'forecast']);
});
