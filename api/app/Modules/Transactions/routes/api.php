<?php

use App\Modules\Transactions\Http\Controllers\TemplateController;
use App\Modules\Transactions\Http\Controllers\TransactionController;
use Illuminate\Support\Facades\Route;

Route::middleware('tenant')->group(function (): void {
    Route::get('transactions', [TransactionController::class, 'index']);
    Route::get('transactions/{id}', [TransactionController::class, 'show'])->whereUlid('id');
    Route::patch('transactions/{id}', [TransactionController::class, 'update'])->whereUlid('id');
    Route::delete('transactions/{id}', [TransactionController::class, 'destroy'])->whereUlid('id');

    // Every POST that can move money.
    Route::middleware('idempotent')->group(function (): void {
        Route::post('transactions', [TransactionController::class, 'store']);
        Route::post('transactions/transfer', [TransactionController::class, 'transfer']);
        Route::post('transactions/bulk', [TransactionController::class, 'bulk']);
        Route::post('transactions/{id}/post', [TransactionController::class, 'post'])->whereUlid('id');
        Route::post('transactions/{id}/submit', [TransactionController::class, 'submit'])->whereUlid('id');
        Route::post('transactions/{id}/void', [TransactionController::class, 'void'])->whereUlid('id');
        Route::post('templates/{id}/use', [TemplateController::class, 'use'])->whereUlid('id');
    });

    Route::get('templates', [TemplateController::class, 'index']);
    Route::post('templates', [TemplateController::class, 'store']);
    Route::get('templates/{id}', [TemplateController::class, 'show'])->whereUlid('id');
    Route::patch('templates/{id}', [TemplateController::class, 'update'])->whereUlid('id');
    Route::delete('templates/{id}', [TemplateController::class, 'destroy'])->whereUlid('id');
});
