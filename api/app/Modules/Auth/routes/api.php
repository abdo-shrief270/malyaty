<?php

use App\Modules\Auth\Http\Controllers\DeviceController;
use App\Modules\Auth\Http\Controllers\EmailVerificationController;
use App\Modules\Auth\Http\Controllers\PasswordController;
use App\Modules\Auth\Http\Controllers\ProfileController;
use App\Modules\Auth\Http\Controllers\SessionController;
use App\Modules\Auth\Http\Controllers\TwoFactorController;
use Illuminate\Support\Facades\Route;

// Open to guests. Limited per address; sign-in also per account.
Route::post('auth/register', [SessionController::class, 'register'])->middleware('throttle:auth-register');
Route::post('auth/login', [SessionController::class, 'login'])->middleware('throttle:auth-login');
Route::post('auth/token', [SessionController::class, 'token'])->middleware('throttle:auth-login');
Route::post('auth/password/forgot', [PasswordController::class, 'forgot'])->middleware('throttle:auth-forgot');
Route::post('auth/password/reset', [PasswordController::class, 'reset'])->middleware('throttle:auth');
Route::post('auth/email/verify', [EmailVerificationController::class, 'verify'])->middleware('throttle:auth');
Route::post('auth/2fa/challenge', [TwoFactorController::class, 'challenge'])->middleware('throttle:auth');

Route::middleware('auth:sanctum')->group(function (): void {
    Route::post('auth/logout', [SessionController::class, 'logout']);
    Route::post('auth/email/resend', [EmailVerificationController::class, 'resend'])->middleware('throttle:auth-email');

    Route::post('auth/2fa/enable', [TwoFactorController::class, 'enable']);
    Route::post('auth/2fa/confirm', [TwoFactorController::class, 'confirm'])->middleware('throttle:auth');
    Route::post('auth/2fa/disable', [TwoFactorController::class, 'disable'])->middleware('throttle:auth');

    Route::get('me', [ProfileController::class, 'show']);
    // Changing the email or the password asks for the current password, so guessing it here is limited too.
    Route::patch('me', [ProfileController::class, 'update'])->middleware('throttle:auth');
    Route::get('me/devices', [DeviceController::class, 'index']);
    Route::delete('me/devices/{id}', [DeviceController::class, 'destroy']);
});
