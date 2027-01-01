<?php

use App\Modules\CreditCards\Http\Controllers\CardController;
use App\Modules\CreditCards\Http\Controllers\CardRewardController;
use App\Modules\CreditCards\Http\Controllers\CardStatementController;
use App\Modules\CreditCards\Http\Controllers\CardSuggestionController;
use Illuminate\Support\Facades\Route;

Route::middleware('tenant')->group(function (): void {
    Route::get('cards', [CardController::class, 'index']);
    Route::get('accounts/{id}/card', [CardController::class, 'show'])->whereUlid('id');
    Route::put('accounts/{id}/card', [CardController::class, 'save'])->whereUlid('id');
    Route::get('accounts/{id}/statements', [CardStatementController::class, 'index'])->whereUlid('id');
    Route::get('accounts/{id}/card/suggestions', [CardSuggestionController::class, 'index'])->whereUlid('id');
    Route::post('accounts/{id}/card/suggestions', [CardSuggestionController::class, 'store'])->whereUlid('id')->middleware('idempotent');
    Route::get('accounts/{id}/rewards', [CardRewardController::class, 'index'])->whereUlid('id');
    Route::post('accounts/{id}/rewards', [CardRewardController::class, 'store'])->whereUlid('id')->middleware('idempotent');
    Route::delete('accounts/{id}/rewards/{reward}', [CardRewardController::class, 'destroy'])->whereUlid(['id', 'reward']);
});
