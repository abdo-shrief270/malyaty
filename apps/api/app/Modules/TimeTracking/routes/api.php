<?php

use App\Modules\TimeTracking\Http\Controllers\TimeEntryController;
use Illuminate\Support\Facades\Route;

Route::middleware('tenant')->group(function (): void {
    Route::get('time-entries', [TimeEntryController::class, 'index']);
    Route::post('time-entries', [TimeEntryController::class, 'store']);
    Route::get('time-entries/{id}', [TimeEntryController::class, 'show'])->whereUlid('id');
    Route::patch('time-entries/{id}', [TimeEntryController::class, 'update'])->whereUlid('id');
    Route::delete('time-entries/{id}', [TimeEntryController::class, 'destroy'])->whereUlid('id');
});
