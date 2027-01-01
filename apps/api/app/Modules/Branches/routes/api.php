<?php

use App\Modules\Branches\Http\Controllers\BranchController;
use Illuminate\Support\Facades\Route;

Route::middleware('tenant')->prefix('branches')->group(function (): void {
    Route::get('/', [BranchController::class, 'index']);
    Route::post('/', [BranchController::class, 'store']);
    Route::get('summary', [BranchController::class, 'summary']);

    Route::whereUlid('id')->group(function (): void {
        Route::patch('{id}', [BranchController::class, 'update']);
        Route::delete('{id}', [BranchController::class, 'destroy']);
        Route::put('{id}/accounts', [BranchController::class, 'accounts']);
    });
});
