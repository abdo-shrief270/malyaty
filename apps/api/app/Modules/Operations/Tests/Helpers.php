<?php

use App\Modules\Auth\Notifications\VerifyEmailNotification;
use App\Modules\Operations\Models\FailedTask;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Laravel\Horizon\Contracts\SupervisorRepository;

require_once __DIR__.'/../../Admin/Tests/Helpers.php';

/** The queue as it is in production, on the real Redis with keys of this test alone. Call forgetQueue() after it. */
function onRedis(): void
{
    $prefix = 'test-'.Str::random(12).':';
    config([
        'queue.default' => 'redis', 'database.redis.options.prefix' => $prefix,
        'database.redis.horizon.options.prefix' => $prefix.'horizon:',
    ]);
    app()->forgetInstance('redis');
    app()->forgetInstance('queue');
    Redis::clearResolvedInstances();
    Queue::clearResolvedInstances();
}

function forgetQueue(): void
{
    $prefix = (string) config('database.redis.options.prefix');
    if (str_starts_with($prefix, 'test-')) {
        // What `keys` gives has the prefix already.
        $keys = array_map(fn (string $key): string => Str::after($key, $prefix), Redis::connection()->keys('*'));
        $keys === [] ? null : Redis::connection()->del(...$keys);
    }
}

/**
 * Horizon with these processes, by `connection:queue`. None: it does not run.
 *
 * @param  array<string, int>  ...$supervisors
 */
function horizonRuns(string $status = 'running', array ...$supervisors): void
{
    $repository = Mockery::mock(SupervisorRepository::class);
    $repository->shouldReceive('all')->andReturn(array_map(fn (array $processes): object => (object) ['name' => 'secret-host:supervisor', 'status' => $status, 'processes' => $processes], $supervisors));
    app()->instance(SupervisorRepository::class, $repository);
}

/** @param  array<string, mixed>  $payload */
function failedTask(array $payload = [], string $exception = 'RuntimeException: Secret words in /app/Secret.php:3', ?string $at = null): FailedTask
{
    $uuid = (string) Str::uuid();

    return FailedTask::query()->create([
        'uuid' => $uuid, 'connection' => 'redis', 'queue' => 'default', 'exception' => $exception."\nStack trace:\n#0 Secret trace", 'failed_at' => $at ?? now(),
        'payload' => json_encode([
            'uuid' => $uuid, 'displayName' => VerifyEmailNotification::class, 'attempts' => 4, 'maxTries' => 5,
            'data' => ['commandName' => SendQueuedNotifications::class, 'command' => 'O:8:"stdClass":1:{s:5:"email";s:19:"secret@example.test";}'], ...$payload,
        ]),
    ]);
}

/** @return array<string, array{key: string, state: string, last_at: string|null}> */
function services(): array
{
    return array_column(panel()->getJson('/api/v1/admin/system')->assertOk()->assertContract()->json('data.services'), null, 'key');
}

function typst(bool $works = true): void
{
    Process::fake(fn () => Process::result(output: 'typst 9.9.9 secret', exitCode: $works ? 0 : 127));
}
