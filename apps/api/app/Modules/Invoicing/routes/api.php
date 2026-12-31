<?php

use App\Modules\Invoicing\Http\Controllers\InvoiceController;
use App\Modules\Invoicing\Http\Controllers\InvoicePdfController;
use App\Modules\Invoicing\Http\Controllers\InvoiceSettingsController;
use App\Modules\Invoicing\Http\Controllers\InvoiceStatusController;
use Illuminate\Support\Facades\Route;

Route::middleware('tenant')->group(function (): void {
    Route::get('invoices', [InvoiceController::class, 'index']);
    Route::post('invoices', [InvoiceController::class, 'store'])->middleware('idempotent');
    Route::whereUlid('id')->group(function (): void {
        Route::get('invoices/{id}', [InvoiceController::class, 'show']);
        Route::patch('invoices/{id}', [InvoiceController::class, 'update']);
        Route::delete('invoices/{id}', [InvoiceController::class, 'destroy']);
        Route::get('invoices/{id}/pdf', InvoicePdfController::class);

        Route::post('invoices/{id}/issue', [InvoiceStatusController::class, 'issue'])->middleware('idempotent');
        Route::post('invoices/{id}/send', [InvoiceStatusController::class, 'send'])->middleware('idempotent');
        Route::post('invoices/{id}/pay', [InvoiceStatusController::class, 'pay'])->middleware('idempotent');
        Route::post('invoices/{id}/void', [InvoiceStatusController::class, 'void']);
    });

    Route::get('invoice-settings', [InvoiceSettingsController::class, 'show']);
    Route::patch('invoice-settings', [InvoiceSettingsController::class, 'update']);
    Route::put('invoice-settings/logo', [InvoiceSettingsController::class, 'putLogo']);
    Route::delete('invoice-settings/logo', [InvoiceSettingsController::class, 'deleteLogo']);
});
