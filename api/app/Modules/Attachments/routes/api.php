<?php

use App\Modules\Attachments\Http\Controllers\AttachmentController;
use App\Modules\Attachments\Http\Controllers\DownloadController;
use Illuminate\Support\Facades\Route;

Route::middleware('tenant')->group(function (): void {
    Route::post('attachments', [AttachmentController::class, 'store'])->middleware('throttle:attachments-upload');
    Route::get('attachments/{id}', [AttachmentController::class, 'show']);
    Route::delete('attachments/{id}', [AttachmentController::class, 'destroy']);
});

// No session, token or workspace header: the signed link names the member it is for (Support\DownloadAccess).
Route::get('attachments/{id}/download', DownloadController::class)->middleware('signed:relative')->name('attachments.download');
