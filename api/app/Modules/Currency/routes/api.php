<?php

use App\Modules\Currency\Http\Controllers\CurrencyController;
use App\Modules\Currency\Http\Controllers\ExchangeRateController;
use Illuminate\Support\Facades\Route;

// A list for everybody who is signed in, in a workspace or not yet. It works while the module is off: picking a
// foreign currency for an account is what switches the module on.
Route::get('currencies', [CurrencyController::class, 'index'])
    ->middleware('auth:sanctum')
    ->withoutMiddleware('module:multi_currency');

// Inside the workspace named by X-Workspace-Id.
Route::middleware('tenant')->group(function (): void {
    Route::get('exchange-rates', [ExchangeRateController::class, 'index']);
    Route::put('exchange-rates/override', [ExchangeRateController::class, 'override']);
    Route::delete('exchange-rates/override', [ExchangeRateController::class, 'removeOverride']);
});
