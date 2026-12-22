<?php

use App\Modules\Categories\Http\Controllers\CategoryController;
use App\Modules\Categories\Http\Controllers\TagController;
use Illuminate\Support\Facades\Route;

Route::middleware('tenant')->group(function (): void {
    Route::get('categories', [CategoryController::class, 'index']);
    Route::post('categories', [CategoryController::class, 'store']);
    Route::post('categories/reorder', [CategoryController::class, 'reorder']);
    Route::get('categories/{id}', [CategoryController::class, 'show'])->whereUlid('id');
    Route::patch('categories/{id}', [CategoryController::class, 'update'])->whereUlid('id');
    Route::delete('categories/{id}', [CategoryController::class, 'destroy'])->whereUlid('id');

    Route::get('tags', [TagController::class, 'index']);
    Route::post('tags', [TagController::class, 'store']);
    Route::get('tags/{id}', [TagController::class, 'show'])->whereUlid('id');
    Route::patch('tags/{id}', [TagController::class, 'update'])->whereUlid('id');
    Route::delete('tags/{id}', [TagController::class, 'destroy'])->whereUlid('id');
});
