<?php

use App\Modules\AccountData\Http\Controllers\AccountDeletionController;
use App\Modules\AccountData\Http\Controllers\DataExportController;
use Illuminate\Support\Facades\Route;

// These work on the signed-in user, not on a workspace.
Route::middleware('auth:sanctum')->group(function (): void {
    Route::get('me/deletion', [AccountDeletionController::class, 'show']);
    // It asks for the password, so guessing that here is limited too.
    Route::delete('me', [AccountDeletionController::class, 'destroy'])->middleware(['two-factor.recent', 'throttle:auth']);

    Route::get('me/data-export', [DataExportController::class, 'show']);
    Route::post('me/data-export', [DataExportController::class, 'store'])->middleware(['two-factor.recent', 'throttle:data-export']);
    Route::post('me/data-export/link', [DataExportController::class, 'link'])->middleware('two-factor.recent');
});

// No session or token: the signed link names the user it is for.
Route::get('data-exports/{id}/download', [DataExportController::class, 'download'])->middleware('signed:relative')->name('data-exports.download');
