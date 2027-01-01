<?php

use App\Modules\Notifications\Http\Controllers\NotificationController;
use App\Modules\Notifications\Http\Controllers\PreferenceController;
use App\Modules\Notifications\Http\Controllers\PushDeviceController;
use Illuminate\Support\Facades\Route;

Route::middleware('tenant')->group(function (): void {
    Route::get('notifications', [NotificationController::class, 'index']);
    Route::get('notifications/summary', [NotificationController::class, 'summary']);
    Route::post('notifications/read-all', [NotificationController::class, 'readAll']);
    Route::post('notifications/{id}/read', [NotificationController::class, 'read'])->whereUlid('id');

    Route::get('notification-preferences', [PreferenceController::class, 'show']);
    Route::put('notification-preferences', [PreferenceController::class, 'update']);
});

// Of a person, whatever workspace they look at.
Route::middleware('auth:sanctum')->group(function (): void {
    Route::get('push-config', [PushDeviceController::class, 'config']);
    Route::get('push-devices', [PushDeviceController::class, 'index']);
    Route::post('push-devices', [PushDeviceController::class, 'store'])->middleware('throttle:push-devices');
    Route::delete('push-devices/{id}', [PushDeviceController::class, 'destroy'])->whereUlid('id');
    Route::post('push-devices/{id}/test', [PushDeviceController::class, 'test'])->whereUlid('id')->middleware('throttle:push-test');
});
