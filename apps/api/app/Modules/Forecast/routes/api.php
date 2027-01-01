<?php

use App\Modules\Forecast\Http\Controllers\ForecastController;
use Illuminate\Support\Facades\Route;

Route::middleware('tenant')->group(function (): void {
    Route::get('safe-to-spend', [ForecastController::class, 'safeToSpend']);
    Route::get('forecast', [ForecastController::class, 'show']);
    Route::get('forecast/settings', [ForecastController::class, 'settings']);
    Route::put('forecast/settings', [ForecastController::class, 'saveSettings']);
});
