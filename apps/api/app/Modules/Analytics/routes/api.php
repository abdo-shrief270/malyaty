<?php

use App\Modules\Analytics\Http\Controllers\ActivityController;
use App\Modules\Analytics\Http\Controllers\EventController;
use App\Modules\Analytics\Http\Controllers\GrowthController;
use Illuminate\Support\Facades\Route;

// What the clients tell. It is the user's, not a workspace's: no X-Workspace-Id.
Route::post('events', [EventController::class, 'store'])->middleware(['auth:sanctum', 'throttle:events']);

// The panel's (Admin\routes\api.php says who gets in). Nothing here changes anything.
Route::middleware(['auth:sanctum', 'admin'])->prefix('admin')->group(function (): void {
    Route::get('growth', [GrowthController::class, 'show']);
    Route::get('users/{id}/activity', [ActivityController::class, 'user']);
    Route::get('workspaces/{id}/activity', [ActivityController::class, 'workspace']);
});
