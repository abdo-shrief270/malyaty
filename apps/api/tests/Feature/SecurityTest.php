<?php

use App\Logging\PrivateLineFormatter;
use App\Modules\Auth\Models\User;
use App\Modules\Auth\Rules\NotAGuessablePassword;
use App\Modules\Tenancy\Models\Role;
use App\Modules\Tenancy\Testing\Tenants;
use Illuminate\Database\QueryException;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route as Router;
use Monolog\Level;
use Monolog\LogRecord;

/*
| What holds for every route of every module, also for the ones that are added later. The rules of each endpoint are
| tested in its module.
*/

/**
 * @return list<array{0: string, 1: string, 2: list<string>}> method, path with made-up ids, middleware
 */
function apiRoutes(): array
{
    return collect(Router::getRoutes()->getRoutes())
        ->filter(fn (Route $route) => str_starts_with($route->uri(), 'api/'))
        ->flatMap(fn (Route $route) => collect($route->methods())->reject(fn (string $method) => $method === 'HEAD')->map(fn (string $method) => [
            $method,
            '/'.preg_replace('/\{[^}]+\}/', '01jaaaaaaaaaaaaaaaaaaaaaaa', $route->uri()),
            $route->gatherMiddleware(),
        ]))->values()->all();
}

it('answers a guest on the public routes only', function () {
    // Every one of these proves itself another way: a password, a code, or a token or signature from an email or link.
    $public = [
        'POST /api/v1/auth/register', 'POST /api/v1/auth/login', 'POST /api/v1/auth/token', 'POST /api/v1/auth/2fa/challenge',
        'POST /api/v1/auth/password/forgot', 'POST /api/v1/auth/password/reset', 'POST /api/v1/auth/email/verify',
        'GET /api/v1/invites/01jaaaaaaaaaaaaaaaaaaaaaaa', 'GET /api/v1/ics/01jaaaaaaaaaaaaaaaaaaaaaaa',
        'GET /api/v1/attachments/01jaaaaaaaaaaaaaaaaaaaaaaa/download', 'GET /api/v1/data-exports/01jaaaaaaaaaaaaaaaaaaaaaaa/download',
    ];

    $open = [];
    foreach (apiRoutes() as [$method, $path]) {
        if ($this->json($method, $path)->status() !== 401) {
            $open[] = "{$method} {$path}";
        }
    }

    // The challenge asks a guest for the challenge string, and a guest without one is a 401 or a 422.
    expect(array_values(array_diff($open, $public)))->toBe([])->and(count(apiRoutes()))->toBeGreaterThan(100);
});

it('refuses the links to files without their signature', function () {
    foreach (['attachments', 'data-exports'] as $kind) {
        $this->getJson("/api/v1/{$kind}/01jaaaaaaaaaaaaaaaaaaaaaaa/download")->assertForbidden();
    }
});

it('lets nobody into a workspace they are not a member of, on any route', function () {
    config(['product.requests_per_minute' => 10_000]);
    $workspace = Tenants::workspace();
    $stranger = Tenants::workspace()->owner;

    foreach (apiRoutes() as [$method, $path, $middleware]) {
        if (! in_array('tenant', $middleware, true)) {
            continue;
        }

        expect([$method, $path, Tenants::as($this, $stranger, $workspace)->json($method, $path)->status()])->toBe([$method, $path, 403]);
    }
});

it('changes nothing for a viewer, whatever they call', function () {
    config(['product.requests_per_minute' => 10_000]);
    $workspace = Tenants::workspace(attributes: ['type' => 'business']);
    $viewer = Tenants::member($workspace, Role::VIEWER);
    $before = (int) DB::table('activity_log')->count();
    // What a member arranges for themselves, and nobody else sees.
    $own = ['/api/v1/me/ui-prefs', '/api/v1/notification-preferences', '/api/v1/notifications/read-all'];

    foreach (apiRoutes() as [$method, $path, $middleware]) {
        if ($method === 'GET' || ! in_array('tenant', $middleware, true) || in_array($path, $own, true)) {
            continue;
        }

        $status = Tenants::as($this, $viewer, $workspace)->withHeader('Idempotency-Key', uniqid())->json($method, $path)->status();
        // Some look at the body or the record first. What a viewer may not do to a real record is tested in each module.
        expect([$method, $path, in_array($status, [403, 404, 422], true) ? 'refused' : $status])->toBe([$method, $path, 'refused']);
    }

    expect((int) DB::table('activity_log')->count())->toBe($before);
});

it('keeps everybody who is no super-admin out of the panel', function () {
    $user = User::factory()->create();

    foreach (apiRoutes() as [$method, $path]) {
        if (str_starts_with($path, '/api/v1/admin/')) {
            expect([$method, $path, $this->actingAs($user, 'sanctum')->json($method, $path)->status()])->toBe([$method, $path, 403]);
        }
    }
});

it('slows down whoever sends more requests than a person can', function () {
    config(['product.requests_per_minute' => 3]);
    $user = User::factory()->create();

    foreach (range(1, 3) as $ignored) {
        $this->actingAs($user, 'sanctum')->getJson('/api/v1/me')->assertOk();
    }

    $this->actingAs($user, 'sanctum')->getJson('/api/v1/me')->assertStatus(429)->assertJsonPath('error.code', 'rate_limited');
    // Somebody else behind the same address goes on.
    $this->actingAs(User::factory()->create(), 'sanctum')->getJson('/api/v1/me')->assertOk();
});

it('keeps what people recorded out of the log', function () {
    $user = User::factory()->create(['email' => 'someone@private.test']);

    try {
        DB::transaction(fn () => DB::table('users')->insert([...(array) DB::table('users')->find($user->id), 'id' => '01jaaaaaaaaaaaaaaaaaaaaaaa']));
        $this->fail('The address is unique.');
    } catch (QueryException $e) {
        $line = (new PrivateLineFormatter)->format(new LogRecord(now()->toImmutable(), 'test', Level::Error, $e->getMessage(), ['exception' => $e]));
    }

    expect($e->getMessage())->toContain('DETAIL')
        ->and($line)->toContain('unique constraint')->toContain('insert into')->toContain('#0 ')
        ->not->toContain('someone@private.test');
});

it('refuses the passwords that are tried first', function (string $password, bool $accepted) {
    $isAccepted = validator(['password' => $password], ['password' => [new NotAGuessablePassword]])->passes();

    expect($isAccepted)->toBe($accepted);
})->with([
    ['12345678', false], ['87654321', false], ['password', false], ['Password1!', false], ['qwertyuiop', false], ['aaaaaaaa', false],
    ['12121212', false], ['Ahmed2020', false], ['abcd1234', false], ['P@ssw0rd', false],
    ['correct horse', true], ['blue-chair-77', true], ['صباح الخير يا مصر', true], ['passage of time', true], ['ahmed likes tea', true],
]);
