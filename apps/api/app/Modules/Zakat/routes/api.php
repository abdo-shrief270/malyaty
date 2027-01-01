<?php

use App\Modules\Zakat\Http\Controllers\ZakatController;
use Illuminate\Support\Facades\Route;

Route::middleware('tenant')->prefix('zakat')->whereUlid('id')->controller(ZakatController::class)->group(function (): void {
    Route::get('/', 'show');
    Route::get('profile', 'profile');
    Route::put('profile', 'saveProfile');
    Route::post('calculate', 'calculate')->middleware('idempotent');
    Route::get('calculations', 'calculations');
    Route::post('calculations/{id}/pay', 'pay')->middleware('idempotent');
});
