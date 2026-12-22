<?php

use Illuminate\Support\Facades\Route;

// The API app serves no pages of its own: the product is the Nuxt app in /web, the super-admin is Filament at /admin
// and the health check is /up (bootstrap/app.php).
Route::get('/', fn () => response()->json(['name' => config('app.name')]));
