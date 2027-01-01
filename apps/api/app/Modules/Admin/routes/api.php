<?php

use App\Modules\Admin\Http\Controllers\AuditLogController;
use App\Modules\Admin\Http\Controllers\ImpersonationController;
use App\Modules\Admin\Http\Controllers\ModuleController;
use App\Modules\Admin\Http\Controllers\PlanController;
use App\Modules\Admin\Http\Controllers\SessionController;
use App\Modules\Admin\Http\Controllers\UserController;
use App\Modules\Admin\Http\Controllers\WorkspaceController;
use Illuminate\Support\Facades\Route;

// The super-admin panel's endpoints. `admin` lets in a super-admin on a browser session and nobody else
// (Http\Middleware\EnsureSuperAdmin). They are platform routes, not tenant routes: no X-Workspace-Id.
Route::middleware(['auth:sanctum', 'admin'])->prefix('admin')->group(function (): void {
    Route::get('session', [SessionController::class, 'show']);

    Route::get('users', [UserController::class, 'index']);
    Route::get('users/{id}', [UserController::class, 'show']);
    Route::get('workspaces', [WorkspaceController::class, 'index']);
    Route::get('workspaces/near-limit', [WorkspaceController::class, 'nearLimit']);
    Route::get('workspaces/{id}', [WorkspaceController::class, 'show']);
    Route::get('plans', [PlanController::class, 'index']);
    Route::get('plans/{id}', [PlanController::class, 'show']);
    Route::get('plan-options', [PlanController::class, 'options']);
    Route::get('modules', [ModuleController::class, 'index']);
    Route::get('audit-log', [AuditLogController::class, 'index']);

    // Everything that changes something also needs the second factor proved in the last minutes, for an admin who
    // has two-factor authentication (in production: every admin).
    Route::middleware('two-factor.recent')->group(function (): void {
        Route::post('users/{id}/suspend', [UserController::class, 'suspend']);
        Route::post('users/{id}/restore', [UserController::class, 'restore']);
        Route::post('users/{id}/sign-out', [UserController::class, 'signOut']);
        Route::delete('users/{id}/devices/{device}', [UserController::class, 'revokeDevice']);

        Route::put('users/{id}/note', [UserController::class, 'changeNote']);

        Route::put('workspaces/{id}/plan', [WorkspaceController::class, 'changePlan']);
        Route::patch('workspaces/{id}/modules/{key}', [WorkspaceController::class, 'switchModule']);
        Route::put('workspaces/{id}/allowances/{metric}', [WorkspaceController::class, 'giveAllowance']);
        Route::delete('workspaces/{id}/allowances/{metric}', [WorkspaceController::class, 'removeAllowance']);
        Route::post('workspaces/{id}/close', [WorkspaceController::class, 'close']);
        Route::post('workspaces/{id}/restore', [WorkspaceController::class, 'restore']);

        Route::post('plans', [PlanController::class, 'store']);
        Route::patch('plans/{id}', [PlanController::class, 'update']);
        Route::delete('plans/{id}', [PlanController::class, 'destroy']);

        Route::post('modules/{key}/pause', [ModuleController::class, 'pause']);
        Route::delete('modules/{key}/pause', [ModuleController::class, 'resume']);

        Route::post('impersonations', [ImpersonationController::class, 'store']);
    });
});

// The impersonated session's own routes. Its user is the impersonated user, so they are outside /admin.
Route::middleware('auth:sanctum')->group(function (): void {
    Route::get('impersonation', [ImpersonationController::class, 'show']);
    Route::delete('impersonation', [ImpersonationController::class, 'destroy']);
});
