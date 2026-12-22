<?php

use App\Modules\Accounts\Http\Controllers\AccountController;
use Illuminate\Support\Facades\Route;

Route::middleware('tenant')->group(function (): void {
    Route::get('accounts', [AccountController::class, 'index']);
    Route::post('accounts', [AccountController::class, 'store']);
    Route::get('accounts/{id}', [AccountController::class, 'show'])->whereUlid('id');
    Route::patch('accounts/{id}', [AccountController::class, 'update'])->whereUlid('id');
    Route::delete('accounts/{id}', [AccountController::class, 'destroy'])->whereUlid('id');
    Route::post('accounts/{id}/archive', [AccountController::class, 'archive'])->whereUlid('id');
});
