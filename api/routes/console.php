<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// What is only kept for a while. A module schedules its own work in its provider.
Schedule::command('auth:clear-resets')->dailyAt('02:10');
Schedule::command('queue:prune-failed --hours=720')->dailyAt('02:20');
