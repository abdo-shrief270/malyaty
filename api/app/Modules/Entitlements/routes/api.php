<?php

use App\Modules\Entitlements\Http\Controllers\CapabilitiesController;
use App\Modules\Entitlements\Http\Controllers\ModuleController;
use App\Modules\Entitlements\Http\Controllers\UiPrefsController;
use App\Modules\Entitlements\Http\Controllers\UsageController;
use Illuminate\Support\Facades\Route;

// All inside the workspace named by X-Workspace-Id.
Route::middleware('tenant')->group(function (): void {
    Route::get('me/capabilities', [CapabilitiesController::class, 'show']);
    Route::get('me/ui-prefs', [UiPrefsController::class, 'show']);
    Route::put('me/ui-prefs', [UiPrefsController::class, 'update']);

    Route::get('modules', [ModuleController::class, 'index']);
    Route::patch('modules/{key}', [ModuleController::class, 'update']);
    Route::get('usage', [UsageController::class, 'index']);
});
