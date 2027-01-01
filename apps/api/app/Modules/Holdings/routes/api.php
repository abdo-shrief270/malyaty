<?php

use App\Modules\Holdings\Http\Controllers\HoldingController;
use App\Modules\Holdings\Http\Controllers\MetalPriceController;
use App\Modules\Holdings\Http\Controllers\NetWorthController;
use Illuminate\Support\Facades\Route;

Route::middleware('tenant')->whereUlid('id')->group(function (): void {
    Route::get('holdings', [HoldingController::class, 'index']);
    Route::post('holdings', [HoldingController::class, 'store'])->middleware('idempotent');
    Route::get('holdings/{id}', [HoldingController::class, 'show']);
    Route::patch('holdings/{id}', [HoldingController::class, 'update']);
    Route::delete('holdings/{id}', [HoldingController::class, 'destroy']);
    Route::get('holdings/{id}/valuations', [HoldingController::class, 'valuations']);
    Route::post('holdings/{id}/valuations', [HoldingController::class, 'value'])->middleware('idempotent');

    Route::get('metal-prices', [MetalPriceController::class, 'index']);
    Route::put('metal-prices/override', [MetalPriceController::class, 'override']);

    Route::get('net-worth', [NetWorthController::class, 'show']);
    Route::get('net-worth/history', [NetWorthController::class, 'history']);
});
