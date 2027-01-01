<?php

use App\Modules\Reports\Http\Controllers\CustomReportController;
use App\Modules\Reports\Http\Controllers\ExportController;
use App\Modules\Reports\Http\Controllers\ReportController;
use Illuminate\Support\Facades\Route;

Route::middleware('tenant')->group(function (): void {
    Route::get('reports/by-category', [ReportController::class, 'byCategory']);
    Route::get('reports/trend', [ReportController::class, 'trend']);
    Route::get('reports/cash-flow', [ReportController::class, 'cashFlow']);

    Route::get('reports/groups', [CustomReportController::class, 'groups']);
    Route::post('reports/custom', [CustomReportController::class, 'show']);
    // The same report with its question fixed. The groups belong to other modules, and ReportGroups refuses them while these are off.
    Route::get('reports/projects', [CustomReportController::class, 'show'])->defaults('show', 'flow')->defaults('by', 'project');
    Route::get('reports/cost-centers', [CustomReportController::class, 'show'])->defaults('show', 'spending')->defaults('by', 'cost_center');

    Route::post('reports/export', [ExportController::class, 'store']);
    Route::get('exports/{id}', [ExportController::class, 'show'])->whereUlid('id');
    Route::get('exports/{id}/download', [ExportController::class, 'download'])->whereUlid('id');
});
