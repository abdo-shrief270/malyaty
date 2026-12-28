<?php

use App\Modules\Tenancy\Http\Controllers\ActivityController;
use App\Modules\Tenancy\Http\Controllers\InviteController;
use App\Modules\Tenancy\Http\Controllers\MemberController;
use App\Modules\Tenancy\Http\Controllers\RoleController;
use App\Modules\Tenancy\Http\Controllers\WorkspaceController;
use Illuminate\Support\Facades\Route;

// User level: no workspace header.
Route::get('invites/{token}', [InviteController::class, 'show'])->middleware('throttle:auth');

Route::middleware('auth:sanctum')->group(function (): void {
    Route::get('me/workspaces', [WorkspaceController::class, 'index']);
    Route::get('workspaces', [WorkspaceController::class, 'index']);
    Route::post('workspaces', [WorkspaceController::class, 'store'])->middleware('throttle:auth');
    Route::post('invites/{token}/accept', [InviteController::class, 'accept'])->middleware('throttle:auth');
});

// Inside the workspace named by X-Workspace-Id.
Route::middleware('tenant')->group(function (): void {
    Route::get('workspaces/{id}', [WorkspaceController::class, 'show']);
    Route::patch('workspaces/{id}', [WorkspaceController::class, 'update']);
    Route::delete('workspaces/{id}', [WorkspaceController::class, 'destroy'])->middleware('two-factor.recent');

    Route::get('members', [MemberController::class, 'index']);
    Route::post('members/invite', [MemberController::class, 'invite'])->middleware('throttle:member-invite');
    Route::get('members/{id}', [MemberController::class, 'show']);
    Route::patch('members/{id}', [MemberController::class, 'update']);
    Route::delete('members/{id}', [MemberController::class, 'destroy']);

    Route::get('permissions', [RoleController::class, 'permissions']);
    Route::get('roles', [RoleController::class, 'index']);
    Route::post('roles', [RoleController::class, 'store']);
    Route::get('roles/{id}', [RoleController::class, 'show']);
    Route::patch('roles/{id}', [RoleController::class, 'update']);
    Route::delete('roles/{id}', [RoleController::class, 'destroy']);

    Route::get('activity', [ActivityController::class, 'index']);
});
