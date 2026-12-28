<?php

use Illuminate\Support\Facades\Route;

// The API app serves no pages of its own: the product and the super-admin panel are the Nuxt app in /web (under
// /app and /admin), and the health check is /up (bootstrap/app.php).
Route::get('/', fn () => response()->json(['name' => config('app.name')]));
