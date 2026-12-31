<?php

use App\Modules\PeopleLedger\Http\Controllers\LoanController;
use App\Modules\PeopleLedger\Http\Controllers\PeopleBalanceController;
use Illuminate\Support\Facades\Route;

Route::middleware('tenant')->group(function (): void {
    Route::get('loans', [LoanController::class, 'index']);
    Route::post('loans', [LoanController::class, 'store'])->middleware('idempotent');
    Route::get('loans/{id}', [LoanController::class, 'show'])->whereUlid('id');
    Route::post('loans/{id}/cancel', [LoanController::class, 'cancel'])->whereUlid('id')->middleware('idempotent');

    Route::get('people-balances', [PeopleBalanceController::class, 'index']);
});
