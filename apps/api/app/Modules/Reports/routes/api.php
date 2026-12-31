<?php

use App\Modules\Reports\Http\Controllers\ReportController;
use Illuminate\Support\Facades\Route;

Route::middleware('tenant')->group(function (): void {
    Route::get('reports/by-category', [ReportController::class, 'byCategory']);
    Route::get('reports/trend', [ReportController::class, 'trend']);
    Route::get('reports/cash-flow', [ReportController::class, 'cashFlow']);
});
