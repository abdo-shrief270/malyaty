<?php

use App\Modules\Contacts\Http\Controllers\ContactController;
use App\Modules\Contacts\Http\Controllers\DueController;
use App\Modules\Contacts\Http\Controllers\DuePaymentController;
use Illuminate\Support\Facades\Route;

Route::middleware('tenant')->group(function (): void {
    Route::get('contacts', [ContactController::class, 'index']);
    Route::post('contacts', [ContactController::class, 'store']);
    Route::get('contacts/{id}', [ContactController::class, 'show'])->whereUlid('id');
    Route::patch('contacts/{id}', [ContactController::class, 'update'])->whereUlid('id');
    Route::delete('contacts/{id}', [ContactController::class, 'destroy'])->whereUlid('id');
    Route::get('contacts/{id}/balance', [ContactController::class, 'balance'])->whereUlid('id');

    Route::get('dues', [DueController::class, 'index']);
    Route::post('dues', [DueController::class, 'store'])->middleware('idempotent');
    Route::get('dues/{id}', [DueController::class, 'show'])->whereUlid('id');
    Route::patch('dues/{id}', [DueController::class, 'update'])->whereUlid('id');
    Route::delete('dues/{id}', [DueController::class, 'destroy'])->whereUlid('id');
    Route::post('dues/{id}/settle', [DuePaymentController::class, 'store'])->whereUlid('id')->middleware('idempotent');
    Route::delete('dues/{id}/payments/{payment}', [DuePaymentController::class, 'destroy'])->whereUlid(['id', 'payment']);
});
