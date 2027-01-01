<?php

use App\Modules\Announcements\Http\Controllers\AdminAnnouncementController;
use App\Modules\Announcements\Http\Controllers\AnnouncementController;
use Illuminate\Support\Facades\Route;

// It is shown to a person, whichever workspace they are in: no X-Workspace-Id. A session that acts as a user sees it and is
// refused the two changes (Admin's GuardImpersonation), so the support counts as nobody.
Route::middleware('auth:sanctum')->group(function (): void {
    Route::get('announcements/current', [AnnouncementController::class, 'current']);
    Route::post('announcements/{id}/seen', [AnnouncementController::class, 'seen']);
    Route::post('announcements/{id}/close', [AnnouncementController::class, 'close']);
});

Route::middleware(['auth:sanctum', 'admin'])->prefix('admin')->group(function (): void {
    Route::get('announcements', [AdminAnnouncementController::class, 'index']);
    Route::get('announcements/{id}', [AdminAnnouncementController::class, 'show']);

    Route::middleware('two-factor.recent')->group(function (): void {
        Route::post('announcements', [AdminAnnouncementController::class, 'store']);
        Route::patch('announcements/{id}', [AdminAnnouncementController::class, 'update']);
        Route::delete('announcements/{id}', [AdminAnnouncementController::class, 'destroy']);
    });
});
