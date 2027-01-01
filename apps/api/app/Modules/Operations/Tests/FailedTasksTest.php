<?php

use App\Modules\AccountData\Jobs\BuildDataExportJob;
use App\Modules\Admin\Models\AdminAuditLog;
use App\Modules\Assistant\Jobs\AnswerMessageJob;
use App\Modules\Auth\Models\User;
use App\Modules\Auth\Notifications\ResetPasswordNotification;
use App\Modules\Auth\Notifications\VerifyEmailNotification;
use App\Modules\Invoicing\Jobs\SendInvoiceMail;
use App\Modules\Kernel\Queue\GoesStale;
use App\Modules\Operations\Actions\RetryFailedTasks;
use App\Modules\Operations\Models\FailedTask;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

require_once __DIR__.'/Helpers.php';

beforeEach(function () {
    $this->url = '/api/v1/admin/system/failed-tasks';
    $this->queued = fn (): array => array_map(fn (string $payload): array => json_decode($payload, true), Queue::connection('redis')->getConnection()->lrange('queues:default', 0, -1));
});

afterEach(fn () => forgetQueue());

it('is for super-admins only, and asks for the second factor again before a change', function () {
    $task = failedTask();
    foreach ([['GET', ''], ['POST', '/retry'], ['POST', "/{$task->uuid}/retry"], ['DELETE', "/{$task->uuid}"]] as [$method, $path]) {
        $this->actingAs(User::factory()->create(), 'sanctum')->json($method, $this->url.$path)->assertApiError(403, 'admin_forbidden')->assertContract();
    }
    asSuperAdmin(User::factory()->withTwoFactor()->create());
    $this->travel(16)->minutes();
    foreach ([['POST', '/retry'], ['POST', "/{$task->uuid}/retry"], ['DELETE', "/{$task->uuid}"]] as [$method, $path]) {
        panel()->json($method, $this->url.$path)->assertApiError(403, 'two_factor_required')->assertContract();
    }
    expect(FailedTask::query()->count())->toBe(1);
});

it('says which task failed, when and why, and nothing of what was in it', function () {
    $this->travelTo('2026-12-31 12:00:00');
    $mail = failedTask(['displayName' => 'Secret name', 'data' => ['commandName' => SendInvoiceMail::class, 'command' => 'Secret']], 'RuntimeException: An invoice could not be mailed (Symfony\Component\Mailer\Exception\TransportException, code 0) secret@example.test', '2026-12-31 10:00:00');
    $address = failedTask([], 'Symfony\Component\Mailer\Exception\TransportException: <secret@example.test> unknown'."\nNext Secret: Karim", '2026-12-31 11:00:00');
    asSuperAdmin();

    $response = panel()->getJson($this->url)->assertOk()->assertContract();
    expect($response->json())->toBe(['data' => [
        ['id' => $address->uuid, 'key' => 'send_queued_notifications:VerifyEmailNotification', 'failed_at' => '2026-12-31T11:00:00Z', 'attempts' => 5, 'reason' => 'mail', 'exception' => 'TransportException', 'can_retry' => true],
        ['id' => $mail->uuid, 'key' => 'send_invoice_mail', 'failed_at' => '2026-12-31T10:00:00Z', 'attempts' => 5, 'reason' => 'mail', 'exception' => 'RuntimeException', 'can_retry' => true],
    ], 'meta' => ['total' => 2, 'next_cursor' => null]])
        ->and(Str::lower($response->getContent()))->not->toContain('secret')->not->toContain('karim');
    expect(json_encode(FailedTask::query()->first()))->not->toContain('ecret');
});

it('sorts the reasons', function (string $exception, string $reason, ?string $name) {
    $task = failedTask(exception: $exception);
    expect([$task->reason(), $task->exceptionName()])->toBe([$reason, $name]);
})->with([
    ['Illuminate\Queue\TimeoutExceededException: x has timed out.', 'timeout', 'TimeoutExceededException'],
    ['Illuminate\Queue\MaxAttemptsExceededException: x', 'too_many_attempts', 'MaxAttemptsExceededException'],
    ['Illuminate\Http\Client\ConnectionException: cURL error 28', 'network', 'ConnectionException'],
    ["GuzzleHttp\\Exception\\ConnectException: x\n\nNext App\\Modules\\Currency\\Feeds\\RateFeedUnavailable: x", 'network', 'ConnectException'],
    ['RedisException: Connection refused', 'network', 'RedisException'],
    ['Symfony\Component\Mime\Exception\RfcComplianceException: Email "x"', 'mail', 'RfcComplianceException'],
    // Without a message, of a class that is gone, without a name, and nothing at all.
    ['LogicException in /app/x.php:3', 'other', 'LogicException'],
    ['App\Old\Gone: x', 'other', 'Gone'],
    ["RuntimeException@anonymous\0/app/x.php: x", 'other', 'RuntimeException'],
    ['', 'other', null],
]);

it('reads a payload that is not as expected', function (array $payload, string $key, ?int $attempts) {
    $task = failedTask($payload);
    expect([$task->taskKey(), $task->attempts()])->toBe([$key, $attempts]);
})->with([
    [['displayName' => 'Closure (Secret.php:12)', 'attempts' => 0, 'maxTries' => null], 'send_queued_notifications', 1],
    [['displayName' => 'Karim', 'data' => [], 'attempts' => null], 'unknown', null],
    // Taken once more to find out that it was tried often enough.
    [['displayName' => null, 'attempts' => 5], 'send_queued_notifications', 5],
]);

it('pages through them, the newest first', function () {
    $tasks = array_map(fn (int $n): string => failedTask(at: '2026-12-31 10:0'.intdiv($n, 2).':00')->uuid, range(0, 4));
    asSuperAdmin();
    [$seen, $cursor] = [[], null];
    do {
        $page = panel()->getJson("{$this->url}?limit=2".($cursor === null ? '' : "&cursor={$cursor}"))->assertOk()->assertContract()->assertJsonPath('meta.total', 5);
        $seen = [...$seen, ...$page->json('data.*.id')];
    } while (($cursor = $page->json('meta.next_cursor')) !== null);
    expect($seen)->toBe(array_reverse($tasks));

    $forged = (new Cursor(['failed_at' => 'yesterday-ish', 'failed_jobs.id' => 'x']))->encode();
    foreach (['cursor=x' => 'cursor', "cursor={$forged}" => 'cursor'] as $query => $field) {
        panel()->getJson("{$this->url}?{$query}")->assertValidationFailed([$field])->assertContract();
    }
});

describe('trying again', function () {
    beforeEach(fn () => onRedis());

    it('takes a mail that failed for good all the way through', function () {
        $user = User::factory()->create();
        config(['mail.default' => 'smtp', 'mail.mailers.smtp' => ['transport' => 'smtp', 'host' => '127.0.0.1', 'port' => 1, 'timeout' => 1]]);
        $work = fn () => Artisan::call('queue:work', ['connection' => 'redis', '--once' => true, '--tries' => 1, '--sleep' => 0]);
        Exceptions::fake();
        $user->notify(new VerifyEmailNotification('https://app.test/verify/secret-token'));
        foreach (range(1, 5) as $ignored) {
            $work();
            $this->travel(11)->minutes();
        }

        asSuperAdmin();
        $task = panel()->getJson($this->url)->assertOk()->assertContract()->json('data.0');
        expect($task)->toMatchArray(['key' => 'send_queued_notifications:VerifyEmailNotification', 'attempts' => 5, 'reason' => 'mail', 'exception' => 'TransportException'])
            ->and(($this->queued)())->toBe([]);

        panel()->postJson("{$this->url}/{$task['id']}/retry")->assertNoContent()->assertContract();
        expect(FailedTask::query()->count())->toBe(0)->and(($this->queued)())->toHaveCount(1)
            ->and(lastAudit('system.task_retried')->only(['subject_type', 'changes']))->toBe(['subject_type' => null, 'changes' => ['task' => 'send_queued_notifications:VerifyEmailNotification']]);
        config(['mail.default' => 'array']);
        $work();
        expect(($this->queued)())->toBe([])->and(DB::table('mail_days')->sum('sent'))->toEqual(1);

        // Gone from the list.
        panel()->postJson("{$this->url}/{$task['id']}/retry")->assertApiError(404, 'not_found')->assertContract();
        panel()->getJson('/api/v1/admin/audit-log')->assertOk()->assertContract()->assertJsonPath('data.0.summary', __('admin::audit.actions.system.task_retried'));
    });

    it('takes the newest 200, and one line in the audit log', function () {
        foreach (range(1, 202) as $n) {
            failedTask(['number' => $n], at: '2026-12-31 10:00:00');
        }
        asSuperAdmin();
        panel()->postJson("{$this->url}/retry")->assertOk()->assertContract()->assertExactJson(['data' => ['retried' => 200, 'left' => 2, 'skipped' => 0]]);
        expect(array_column(($this->queued)(), 'number'))->toBe(range(202, 3))->and(array_unique(array_column(($this->queued)(), 'attempts')))->toBe([0]);
        panel()->postJson("{$this->url}/retry")->assertExactJson(['data' => ['retried' => 2, 'left' => 0, 'skipped' => 0]]);
        panel()->postJson("{$this->url}/retry")->assertExactJson(['data' => ['retried' => 0, 'left' => 0, 'skipped' => 0]]);
        expect(AdminAuditLog::query()->where('action', 'system.task_retried')->orderBy('id')->get()->pluck('changes')->all())->toBe([['count' => 200], ['count' => 2]]);
    });

    it('leaves out what cannot be queued, and stops when the queue is broken', function () {
        Exceptions::fake();
        $good = failedTask(at: '2026-12-31 10:00:00');
        $broken = failedTask(['data' => ['command' => 'not to be read']], at: '2026-12-31 11:00:00');
        asSuperAdmin();
        panel()->postJson("{$this->url}/retry")->assertExactJson(['data' => ['retried' => 1, 'left' => 1, 'skipped' => 0]]);
        expect(array_column(($this->queued)(), 'uuid'))->toBe([$good->uuid]);
        panel()->postJson("{$this->url}/{$broken->uuid}/retry")->assertStatus(500);
        expect(FailedTask::query()->pluck('uuid')->all())->toBe([$broken->uuid])->and(AdminAuditLog::query()->where('action', 'system.task_retried')->count())->toBe(1);

        foreach (range(1, 5) as $ignored) {
            failedTask();
        }
        config(['queue.connections.redis.connection' => 'gone']);
        app()->forgetInstance('queue');
        Queue::clearResolvedInstances();
        panel()->postJson("{$this->url}/retry")->assertOk()->assertExactJson(['data' => ['retried' => 0, 'left' => 6, 'skipped' => 0]]);
        // Nothing was queued, so nothing is said.
        expect(AdminAuditLog::query()->where('action', 'system.task_retried')->count())->toBe(1);
    });

    it('does not run again what would do nothing or harm', function () {
        $this->travelTo('2026-12-31 12:00:00');
        $queued = fn (string $ago): int => now()->sub($ago)->getTimestamp();
        $answer = failedTask(['displayName' => AnswerMessageJob::class, 'data' => ['commandName' => AnswerMessageJob::class]]);
        $expired = failedTask(['createdAt' => $queued('48 hours')]);
        $valid = failedTask(['createdAt' => $queued('47 hours')]);
        // Without the moment it was queued, the one it failed at.
        $old = failedTask(['displayName' => ResetPasswordNotification::class], at: '2026-12-31 11:00:00');
        $copy = failedTask(['displayName' => BuildDataExportJob::class, 'data' => ['commandName' => BuildDataExportJob::class]], at: '2026-12-02 12:00:00');

        asSuperAdmin();
        $listed = panel()->getJson($this->url)->assertOk()->assertContract()->json('data');
        expect(array_column($listed, 'can_retry', 'id'))->toEqual([$answer->uuid => false, $expired->uuid => false, $valid->uuid => true, $old->uuid => false, $copy->uuid => true]);

        foreach ([$answer, $expired, $old] as $task) {
            panel()->postJson("{$this->url}/{$task->uuid}/retry")->assertApiError(409, 'task_not_retryable')->assertContract()->assertJsonPath('error.message', __('operations::errors.task_not_retryable'));
        }
        expect(($this->queued)())->toBe([])->and(AdminAuditLog::query()->where('action', 'like', 'system.%')->count())->toBe(0);

        panel()->postJson("{$this->url}/retry")->assertOk()->assertContract()->assertExactJson(['data' => ['retried' => 2, 'left' => 0, 'skipped' => 3]]);
        expect(array_column(($this->queued)(), 'uuid'))->toBe([$valid->uuid, $copy->uuid])->and(lastAudit('system.task_retried')->changes)->toBe(['count' => 2]);
        panel()->deleteJson("{$this->url}/{$answer->uuid}")->assertNoContent();
    });

    it('reaches the ones behind many that cannot run again', function () {
        $good = failedTask(at: '2026-12-31 09:00:00');
        foreach (range(1, 201) as $ignored) {
            failedTask(['displayName' => AnswerMessageJob::class], at: '2026-12-31 10:00:00');
        }
        $this->travelTo('2026-12-31 12:00:00');
        asSuperAdmin();
        panel()->postJson("{$this->url}/retry")->assertExactJson(['data' => ['retried' => 1, 'left' => 0, 'skipped' => 201]]);
        expect(array_column(($this->queued)(), 'uuid'))->toBe([$good->uuid]);
    });

    it('queues nothing that the audit log could not take down', function () {
        Exceptions::fake();
        $task = failedTask();
        asSuperAdmin();
        AdminAuditLog::creating(fn () => throw new RuntimeException('No room'));
        panel()->postJson("{$this->url}/{$task->uuid}/retry")->assertStatus(500);
        expect(($this->queued)())->toBe([])->and(FailedTask::query()->count())->toBe(1);
        panel()->postJson("{$this->url}/retry")->assertStatus(500);
        expect(($this->queued)())->toBe([])->and(FailedTask::query()->count())->toBe(1);
    });

    it('keeps the line about all of them, whatever breaks after the queue took them', function () {
        Exceptions::fake();
        failedTask();
        failedTask();
        failedTask(['data' => ['command' => 'not to be read']]);
        asSuperAdmin();
        AdminAuditLog::updating(fn () => throw new RuntimeException('No room'));
        panel()->postJson("{$this->url}/retry")->assertOk()->assertExactJson(['data' => ['retried' => 2, 'left' => 1, 'skipped' => 0]]);
        // What was about to be tried: the count could not be corrected.
        expect(($this->queued)())->toHaveCount(2)->and(lastAudit('system.task_retried')->changes)->toBe(['count' => 3]);
    });

    it('removes one without trying it', function () {
        $task = failedTask();
        $other = failedTask();
        asSuperAdmin();
        panel()->deleteJson("{$this->url}/{$task->uuid}")->assertNoContent()->assertContract();
        expect(FailedTask::query()->pluck('uuid')->all())->toBe([$other->uuid])->and(($this->queued)())->toBe([])
            ->and(lastAudit('system.task_removed')->changes)->toBe(['task' => 'send_queued_notifications:VerifyEmailNotification']);
        foreach ([$task->uuid, 'x', '01jabcdefghjkmnpqrstvwxyz0'] as $id) {
            panel()->deleteJson("{$this->url}/{$id}")->assertApiError(404, 'not_found')->assertContract();
        }
    });

    it('queues it once when two try it at the same time', function (string $which) {
        // Two real connections: a second one sees only what is committed, so this leaves the transaction of the test.
        DB::rollBack();
        $admin = User::factory()->create();
        $task = failedTask();
        try {
            // Another request that took the task and has not ended yet.
            $other = Process::env(['TEST_DB' => json_encode([config('database.connections.pgsql'), $task->uuid])])->start([PHP_BINARY, '-r', <<<'PHP'
                [$db, $uuid] = json_decode(getenv('TEST_DB'), true);
                $pdo = new PDO("pgsql:host={$db['host']};port={$db['port']};dbname={$db['database']}", $db['username'], $db['password']);
                $pdo->beginTransaction();
                $pdo->prepare('delete from failed_jobs where uuid = ?')->execute([$uuid]);
                echo 'held';
                usleep(500_000);
                $pdo->commit();
                PHP]);
            $other->waitUntil(fn (string $type, string $output) => $output === 'held');

            $retry = app(RetryFailedTasks::class);
            $which === 'one' ? expect(fn () => $retry->one($admin, $task->uuid))->toThrow(ModelNotFoundException::class) : expect($retry->all($admin))->toBe(['retried' => 0, 'left' => 0, 'skipped' => 0]);
            expect(($this->queued)())->toBe([])->and(AdminAuditLog::query()->count())->toBe(0);
            $other->wait();
        } finally {
            FailedTask::query()->delete();
            $admin->forceDelete();
        }
    })->with(['one', 'all']);
});

it('has decided for every job and email whether it may run again days later', function () {
    // A new one fails here. What does harm, or nothing, when it is run again by hand implements Kernel\Queue\GoesStale, or looks
    // when it runs whether it is still wanted. Then add it.
    $found = [];
    foreach (glob(app_path('Modules/*/{Jobs,Notifications,Listeners,Mail}/*.php'), GLOB_BRACE) ?: [] as $file) {
        $class = 'App\\'.str_replace('/', '\\', substr($file, strlen(app_path('/')), -4));
        if (is_a($class, ShouldQueue::class, true) && ! (new ReflectionClass($class))->isAbstract()) {
            $found[class_basename($class)] = is_a($class, GoesStale::class, true) ? $class::freshFor() : null;
        }
    }

    expect($found)->toEqual([
        // The credit is back and the person was told.
        'AnswerMessageJob' => 0, 'WriteInsightJob' => 0,
        // The person was told, and makes the file of the report anew.
        'BuildExportJob' => 0,
        // Their links: two days, an hour, a week.
        'VerifyEmailNotification' => 2880, 'ResetPasswordNotification' => 60, 'WorkspaceInvitation' => 10080,
        // They speak of today: days to download it in, and the cost of this month.
        'DataExportReady' => 1440, 'AiLimitEmail' => 1440,
        // These look when they run.
        'AccountDeleted' => null, 'FeedbackAnswered' => null, 'SendInvoiceMail' => null, 'BuildDataExportJob' => null,
        // What is due on the day they run. What was recorded or announced already is not again.
        'FetchExchangeRates' => null, 'ProcessScheduled' => null, 'RemindOfExpiringAttachments' => null,
        'AnnounceReminders' => null, 'CloseCardStatements' => null, 'RememberPaid' => null, 'FetchMetalPrices' => null,
        // A summary of one day, and a try that somebody waits for.
        'SendSummary' => 1440, 'SendTestPush' => 10,
        // They ask again whether it is still so and still wanted, and tell each once.
        'TellMembers' => null, 'DeliverNotification' => null, 'SendPush' => null, 'MakeWorkspaceReminders' => null, 'QueueWorkspaceMails' => null,
        // It reads what is spent now, and says each threshold once.
        'CheckBudgets' => null,
    ]);
});
