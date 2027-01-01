<?php

use App\Modules\Departments\Http\Controllers\DepartmentController;
use Illuminate\Support\Facades\Route;

Route::middleware('tenant')->prefix('departments')->group(function (): void {
    Route::get('/', [DepartmentController::class, 'index']);
    Route::post('/', [DepartmentController::class, 'store']);
    Route::get('summary', [DepartmentController::class, 'summary']);

    Route::whereUlid('id')->group(function (): void {
        Route::patch('{id}', [DepartmentController::class, 'update']);
        Route::delete('{id}', [DepartmentController::class, 'destroy']);
    });
});
