<?php

use App\Modules\Auth\Models\User;
use App\Modules\Auth\Support\Totp;
use Illuminate\Support\Facades\Auth;
use Pest\TestSuite;
use Tests\TestCase;

/**
 * The test client for one more request. Laravel keeps the guards, and the user they resolved, between the requests
 * of one test. A real request starts without them, so every request here does too.
 */
function fresh(): TestCase
{
    Auth::forgetGuards();
    $test = TestSuite::getInstance()->test;
    assert($test instanceof TestCase);

    return $test;
}

/** The next requests come from the web app: same site, cookie session. */
function asBrowser(): TestCase
{
    $test = fresh();

    return $test->withHeader('Origin', 'http://localhost:3000');
}

/** The next requests come from a mobile device with this token. */
function asDevice(string $token): TestCase
{
    return asSomebodyNew()->withToken($token);
}

/** Forgets the session, the headers and the signed-in user: the next request is somebody new. */
function asSomebodyNew(): TestCase
{
    Auth::forgetGuards();
    app('session')->flush();
    app('session')->regenerate();

    return fresh()->flushHeaders();
}

function signedInBrowser(?User $user = null, string $password = 'password'): User
{
    $user ??= User::factory()->create();
    asBrowser()->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => $password])->assertOk();

    return $user;
}

function codeFor(string $secret): string
{
    return Totp::at($secret, time());
}
