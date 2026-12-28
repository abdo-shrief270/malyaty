<?php

use App\Modules\Auth\Models\User;
use Illuminate\Support\Facades\DB;

it('answers the health check', function () {
    $this->get('/up')->assertOk();
});

it('names the product from configuration, never from a hardcoded string', function () {
    config(['app.name' => 'Configured name']);

    $this->getJson('/')->assertOk()->assertExactJson(['name' => 'Configured name']);
});

it('answers unknown API routes with JSON', function () {
    $this->get('/api/v1/nothing-here')
        ->assertNotFound()
        ->assertHeader('content-type', 'application/json');
});

it('runs on PostgreSQL with the migrations applied', function () {
    expect(DB::connection()->getDriverName())->toBe('pgsql');

    $user = User::factory()->create();

    expect(User::query()->whereKey($user->getKey())->exists())->toBeTrue();
});

it('serves no admin pages of its own: the super-admin panel is part of the web app', function () {
    $this->get('/admin')->assertNotFound();
    $this->get('/admin/login')->assertNotFound();
});

it('allows the web app, and only the web app, to call the API from a browser', function () {
    $allowed = config('cors.allowed_origins.0');

    $this->options('/api/v1/anything', [], ['Origin' => $allowed, 'Access-Control-Request-Method' => 'GET'])
        ->assertHeader('Access-Control-Allow-Origin', $allowed)
        ->assertHeader('Access-Control-Allow-Credentials', 'true');

    // Another origin is never echoed back, so its browser refuses the response.
    $elsewhere = $this->options('/api/v1/anything', [], ['Origin' => 'https://elsewhere.example', 'Access-Control-Request-Method' => 'GET']);

    expect($elsewhere->headers->get('Access-Control-Allow-Origin'))->not->toBe('https://elsewhere.example');
});

it('runs on the test drivers whatever the shell or the dev stack sets', function () {
    expect(app()->environment())->toBe('testing')
        ->and(config('cache.default'))->toBe('array')
        ->and(config('queue.default'))->toBe('sync')
        ->and(config('session.driver'))->toBe('array')
        ->and(config('mail.default'))->toBe('array');
});
