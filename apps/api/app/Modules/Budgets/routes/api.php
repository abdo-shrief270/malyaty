<?php

use App\Modules\Budgets\Http\Controllers\BudgetController;
use App\Modules\Budgets\Http\Controllers\BudgetModeController;
use App\Modules\Budgets\Http\Controllers\EnvelopeController;
use Illuminate\Support\Facades\Route;

Route::middleware('tenant')->group(function (): void {
    Route::put('workspace/budget-mode', BudgetModeController::class);

    Route::get('budgets', [BudgetController::class, 'index']);
    Route::post('budgets', [BudgetController::class, 'store']);
    Route::get('budgets/status', [BudgetController::class, 'status']);
    Route::put('budgets/category-limits', [BudgetController::class, 'saveLimits']);
    Route::whereUlid('id')->group(function (): void {
        Route::get('budgets/{id}', [BudgetController::class, 'show']);
        Route::patch('budgets/{id}', [BudgetController::class, 'update']);
        Route::delete('budgets/{id}', [BudgetController::class, 'destroy']);
    });

    Route::get('envelopes', [EnvelopeController::class, 'show']);
    Route::put('envelopes', [EnvelopeController::class, 'update']);
});
