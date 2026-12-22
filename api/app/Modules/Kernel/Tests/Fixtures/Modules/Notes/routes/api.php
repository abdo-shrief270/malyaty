<?php

use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Http\Pagination\CursorPage;
use App\Modules\Kernel\Money\MoneyRule;
use App\Modules\Kernel\Tests\Fixtures\Modules\Notes\Models\Note;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Route;

Route::get('/kernel-notes', fn (Request $request) => CursorPage::respond(Note::query(), $request, JsonResource::class));
Route::get('/kernel-notes/by-title', fn (Request $request) => CursorPage::respond(Note::query()->orderBy('title'), $request, JsonResource::class));
Route::get('/kernel-notes/{note}', fn (Note $note) => ['data' => ['id' => $note->id]]);
Route::post('/kernel-notes', function (Request $request) {
    $data = $request->validate(['title' => ['required', 'string'], 'price' => ['sometimes', new MoneyRule]]);

    return response()->json(['data' => ['id' => Note::query()->create(['title' => $data['title']])->id]], 201);
})->middleware('idempotent');
Route::post('/kernel-notes/refused', fn () => throw ApiException::conflict('conflict'))->middleware('idempotent');
Route::post('/kernel-notes/crashed', function () {
    Note::query()->create(['title' => 'Written before the crash']);

    throw new RuntimeException('secret detail');
})->middleware('idempotent');
Route::get('/kernel-errors/api', fn () => throw ApiException::quotaExceeded('ai_credits', '2027-01-01'));
Route::get('/kernel-errors/auth', fn () => throw new AuthenticationException);
Route::get('/kernel-errors/authorization', fn () => throw new AuthorizationException);
Route::get('/kernel-errors/crash', fn () => throw new RuntimeException('secret detail'));
Route::get('/kernel-errors/hello', fn () => ['message' => __('kernel_notes::messages.hello')]);
