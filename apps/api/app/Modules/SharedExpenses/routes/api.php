<?php

use App\Modules\SharedExpenses\Http\Controllers\SharedExpenseController;
use Illuminate\Support\Facades\Route;

Route::middleware('tenant')->group(function (): void {
    Route::get('shared-expenses', [SharedExpenseController::class, 'index']);
    Route::post('shared-expenses', [SharedExpenseController::class, 'store'])->middleware('idempotent');
    Route::get('shared-expenses/{id}', [SharedExpenseController::class, 'show'])->whereUlid('id');
    Route::patch('shared-expenses/{id}', [SharedExpenseController::class, 'update'])->whereUlid('id');
    Route::delete('shared-expenses/{id}', [SharedExpenseController::class, 'destroy'])->whereUlid('id');
});
