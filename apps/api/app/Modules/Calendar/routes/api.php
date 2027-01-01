<?php

use App\Modules\Calendar\Http\Controllers\CalendarController;
use App\Modules\Calendar\Http\Controllers\FeedController;
use App\Modules\Calendar\Http\Controllers\ReadFeedController;
use Illuminate\Support\Facades\Route;

Route::middleware('tenant')->whereUlid('id')->group(function (): void {
    Route::get('calendar', CalendarController::class);
    Route::get('calendar-feeds', [FeedController::class, 'index']);
    // Never `idempotent`: that would keep the answer, and the address with it.
    Route::post('calendar-feeds', [FeedController::class, 'store']);
    Route::get('calendar-feeds/{id}', [FeedController::class, 'show']);
    Route::patch('calendar-feeds/{id}', [FeedController::class, 'update']);
    Route::delete('calendar-feeds/{id}', [FeedController::class, 'destroy']);
});

// No session, token or workspace header: the address names the feed, and Support\FeedAccess asks for whom it is.
Route::get('ics/{token}', ReadFeedController::class)->middleware('throttle:calendar-feed');
