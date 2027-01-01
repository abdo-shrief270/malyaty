<?php

use App\Modules\Accounts\Testing\Accounts;
use App\Modules\Ai\Models\AiJob;
use App\Modules\Ai\Models\AiSettings;
use App\Modules\Auth\Models\User;
use App\Modules\Auth\Notifications\VerifyEmailNotification;
use App\Modules\Currency\Models\ExchangeRate;
use App\Modules\Kernel\Testing\RestrictedDatabaseRole;
use App\Modules\Operations\Models\TimedTask;
use App\Modules\Tenancy\Testing\Tenants;
use App\Modules\Transactions\Testing\Transactions;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Scheduling\Event as Task;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Mail\Message;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Laravel\Horizon\Contracts\SupervisorRepository;

require_once __DIR__.'/Helpers.php';

/** A file on a record of the workspace, as a row and nothing on a disk. */
function fileRow(string $workspaceId, string $userId, int $size): void
{
    DB::table('attachments')->insert([
        'id' => Str::lower((string) Str::ulid()), 'workspace_id' => $workspaceId, 'attachable_type' => 'transaction', 'attachable_id' => Str::lower((string) Str::ulid()), 'kind' => 'receipt', 'disk' => 'local',
        'path' => 'Secret-'.Str::random(8), 'original_name' => 'Secret.pdf', 'mime' => 'application/pdf', 'size' => $size, 'uploaded_by' => $userId, 'created_at' => now(), 'updated_at' => now(),
    ]);
}

function taskOf(string $key): Task
{
    return collect(app(Schedule::class)->events())->sole(fn (Task $task) => TimedTask::keyOf($task) === $key);
}

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-12-31 22:30', 'UTC'));
    typst();
    onRedis();
    horizonRuns('running', ['redis:default' => 3], ['redis_long:long' => 1]);
    $this->system = fn (): array => panel()->getJson('/api/v1/admin/system')->assertOk()->assertContract()->json('data');
});

afterEach(fn () => forgetQueue());

it('is a part of the panel, for super-admins only', function () {
    $this->actingAs(User::factory()->create(), 'sanctum')->getJson('/api/v1/admin/system')->assertApiError(403, 'admin_forbidden')->assertContract();
    asSuperAdmin();
    expect(panel()->getJson('/api/v1/admin/session')->assertOk()->assertContract()->json('data.sections'))->toContain('system');
});

it('answers on a platform where nothing happened yet', function () {
    asSuperAdmin();
    RestrictedDatabaseRole::assume();

    expect(($this->system)())->toBe([
        'checked_at' => '2026-12-31T22:30:00Z',
        'queue' => ['waiting' => 0, 'oldest_seconds' => null, 'workers' => 4],
        'failed' => ['count' => 0, 'oldest_at' => null],
        'emails' => ['today' => 0, 'limit' => 100],
        'files' => ['bytes' => 0, 'count' => 0],
        'services' => [
            ['key' => 'database', 'state' => 'working', 'last_at' => null],
            ['key' => 'queue', 'state' => 'working', 'last_at' => null],
            // The tests send nothing.
            ['key' => 'mail', 'state' => 'off', 'last_at' => null],
            ['key' => 'exchange_rates', 'state' => 'warning', 'last_at' => null],
            ['key' => 'claude', 'state' => 'off', 'last_at' => null],
            ['key' => 'pdf', 'state' => 'working', 'last_at' => null],
        ],
        'timed' => [],
    ]);
});

describe('the queue', function () {
    it('counts what could run now over all queues, and since when the first waits', function () {
        asSuperAdmin();
        $job = fn (): Closure => fn () => null;
        Queue::connection('redis_long')->push($job());
        $this->travel(90)->seconds();
        Queue::connection('redis')->push($job());
        Queue::connection('redis')->push($job());
        Queue::connection('redis')->later(600, $job());
        $this->travel(10)->seconds();

        expect(($this->system)()['queue'])->toMatchArray(['waiting' => 3, 'workers' => 4]);
    });

    it('says how long the first one waits since it was put in again, not since it was first', function () {
        asSuperAdmin();
        Queue::connection('redis')->pushRaw(json_encode(['uuid' => 'x', 'displayName' => 'x', 'createdAt' => now()->subDay()->getTimestamp()]));
        // Horizon's clock is not the one of the test.
        $this->travelTo(now()->setTimestamp(time() + 30));
        signInToWeb(User::query()->sole());
        expect(($this->system)()['queue']['oldest_seconds'])->toBeGreaterThan(25)->toBeLessThan(60);
    });

    it('finds the workers where Horizon writes them, and forgets those that stopped', function () {
        app()->forgetInstance(SupervisorRepository::class);
        $horizon = Redis::connection('horizon');
        foreach (['now' => 5, 'before' => 60] as $name => $ago) {
            $horizon->hmset("supervisor:{$name}", ['name' => $name, 'master' => 'm', 'pid' => 1, 'status' => 'running', 'processes' => '{"redis:default":2,"redis_long:long":1}', 'options' => '{}']);
            $horizon->zadd('supervisors', now()->getTimestamp() - $ago, $name);
        }
        asSuperAdmin();
        expect(($this->system)()['queue']['workers'])->toBe(3);
        $this->travel(1)->minutes();
        expect(($this->system)()['queue']['workers'])->toBe(0)->and(services()['queue']['state'])->toBe('down');
    });

    it('is down without workers, and warns when a queue has none', function () {
        asSuperAdmin();
        foreach ([
            [[], 0, 'down'], [['running', ['redis:default' => 0]], 0, 'down'], [['paused', ['redis:default' => 3], ['redis_long:long' => 1]], 0, 'down'], [['running', ['redis:default' => 3]], 3, 'warning'],
        ] as [$horizon, $workers, $state]) {
            horizonRuns(...$horizon);
            $system = ($this->system)();
            expect([$system['queue']['workers'], $system['services'][1]['state']])->toBe([$workers, $state]);
        }
    });
});

describe('emails', function () {
    it('counts what the mail service took, for each address, in days of UTC', function () {
        asSuperAdmin();
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.transport' => 'array']);
        $send = fn (string ...$to) => Mail::mailer('array')->raw('Secret words', fn (Message $message) => $message->to($to[0])->bcc(array_slice($to, 1))->subject('Secret'));
        $send('a@example.test');
        $this->travel(5)->minutes();
        $send('b@example.test', 'c@example.test');
        config(['mail.mailers.smtp.transport' => 'smtp']);
        expect(($this->system)()['emails'])->toBe(['today' => 3, 'limit' => 100])->and(services()['mail'])->toBe(['key' => 'mail', 'state' => 'working', 'last_at' => '2026-12-31T22:35:00Z']);

        // It is a new day in Cairo since half an hour, and not for the service until midnight in UTC.
        $this->travelTo(Carbon::parse('2027-01-01 00:00', 'UTC'));
        signInToWeb(User::query()->sole());
        expect(($this->system)()['emails']['today'])->toBe(0)->and(services()['mail']['last_at'])->toBe('2026-12-31T22:35:00Z');
    });

    it('counts none that did not leave, and never stands in the way of one', function () {
        config(['mail.mailers.smtp' => ['transport' => 'smtp', 'host' => '127.0.0.1', 'port' => 1, 'timeout' => 1]]);
        rescue(fn () => Mail::mailer('smtp')->raw('x', fn (Message $message) => $message->to('a@example.test')), report: false);
        expect(DB::table('mail_days')->count())->toBe(0);

        Exceptions::fake();
        DB::statement('alter table mail_days rename to elsewhere');
        Mail::raw('x', fn (Message $message) => $message->to('a@example.test'));
        expect(Mail::mailer('array')->getSymfonyTransport()->messages())->toHaveCount(1)->and(DB::scalar('select 1'))->toBe(1);
        Exceptions::assertReportedCount(1);
    });

    it('warns at the limit, and when the last one could not be sent', function () {
        asSuperAdmin();
        config(['mail.default' => 'smtp']);
        failedTask(exception: 'Symfony\Component\Mailer\Exception\TransportException: 550 secret@example.test', at: now()->subHours(2));
        expect(services()['mail']['state'])->toBe('warning');

        DB::table('mail_days')->insert(['day' => '2026-12-31', 'sent' => 99, 'last_at' => now()->subHour()]);
        failedTask(exception: 'RuntimeException: something else');
        expect(services()['mail']['state'])->toBe('working');

        config(['operations.mail_daily_limit' => 99]);
        expect(services()['mail']['state'])->toBe('warning');
        config(['operations.mail_daily_limit' => null]);
        expect(services()['mail']['state'])->toBe('working')->and(($this->system)()['emails'])->toBe(['today' => 99, 'limit' => null]);
    });
});

it('adds up the files of all workspaces, by what the table says', function () {
    foreach ([3_000_000_000, 5] as $size) {
        $workspace = Tenants::workspace();
        fileRow($workspace->id, $workspace->owner_id, $size);
    }
    asSuperAdmin();
    RestrictedDatabaseRole::assume();
    expect(($this->system)()['files'])->toBe(['bytes' => 3_000_000_005, 'count' => 2]);
});

it('looks at the rates of the feed, not at those of a workspace', function () {
    $workspace = Tenants::workspace();
    asSuperAdmin();
    $row = fn (string $on, Carbon $at, ?string $workspaceId = null) => DB::table('exchange_rates')->insert([
        'id' => Str::lower((string) Str::ulid()), 'workspace_id' => $workspaceId, 'rate_on' => $on, 'base' => 'USD', 'quote' => 'EGP', 'rate' => '48.5', 'source' => $workspaceId === null ? 'frankfurter' : ExchangeRate::MANUAL, 'created_at' => $at, 'updated_at' => $at,
    ]);
    $row('2026-12-28', now()->subDays(2));
    // Filled in later, for a day that was missed.
    $row('2026-12-01', now());
    $row('2026-12-31', now(), $workspace->id);
    expect(services()['exchange_rates'])->toBe(['key' => 'exchange_rates', 'state' => 'warning', 'last_at' => '2026-12-29T22:30:00Z']);

    $row('2026-12-29', now()->subDays(2)->addMinute());
    RestrictedDatabaseRole::assume();
    expect(services()['exchange_rates']['state'])->toBe('working');
});

it('says when Claude last answered', function () {
    $user = asSuperAdmin();
    $call = fn (string $status, int $minutesAgo) => AiJob::query()->forceCreate(['user_id' => $user->id, 'kind' => 'assistant', 'status' => $status, 'model' => 'secret-model', 'created_at' => now()->subMinutes($minutesAgo)]);
    config(['services.anthropic.key' => 'secret-key']);
    expect(services()['claude'])->toBe(['key' => 'claude', 'state' => 'working', 'last_at' => null]);

    foreach ([60, 50, 40, 20, 10] as $minutes) {
        $call('failed', $minutes);
    }
    $call('done', 30);
    expect(services()['claude'])->toBe(['key' => 'claude', 'state' => 'working', 'last_at' => '2026-12-31T22:00:00Z']);
    $call('failed', 5);
    expect(services()['claude']['state'])->toBe('warning');

    AiSettings::query()->forceCreate(['id' => 1, 'is_enabled' => false]);
    expect(services()['claude'])->toMatchArray(['state' => 'off', 'last_at' => '2026-12-31T22:00:00Z']);
});

describe('one that is broken', function () {
    it('is down, and the rest is still told', function () {
        asSuperAdmin();
        Exceptions::fake();
        typst(works: false);
        config(['queue.connections.redis.connection' => 'gone', 'services.anthropic.key' => 'x']);
        foreach (['attachments', 'exchange_rates', 'ai_jobs', 'mail_days', 'timed_tasks'] as $table) {
            DB::statement("alter table {$table} rename to {$table}_elsewhere");
        }

        $system = ($this->system)();
        expect(array_column($system['services'], 'state', 'key'))->toBe(['database' => 'working', 'queue' => 'down', 'mail' => 'down', 'exchange_rates' => 'down', 'claude' => 'down', 'pdf' => 'down'])
            ->and($system['queue'])->toBe(['waiting' => null, 'oldest_seconds' => null, 'workers' => 4])->and($system['files'])->toBe(['bytes' => null, 'count' => null])
            ->and($system['emails'])->toBe(['today' => null, 'limit' => 100])->and($system['timed'])->toBe([])->and($system['failed']['count'])->toBe(0);
    });

    it('does not take longer than two seconds', function () {
        asSuperAdmin();
        Exceptions::fake();
        // A port where nobody answers, and a table that somebody holds.
        config(['database.redis.default.port' => 1]);
        app('redis')->purge('default');
        config(['database.connections.second' => config('database.connections.pgsql')]);
        DB::connection('second')->beginTransaction();
        DB::connection('second')->statement('lock table exchange_rates in access exclusive mode');
        try {
            $started = microtime(true);
            $system = ($this->system)();
            $took = microtime(true) - $started;
        } finally {
            DB::connection('second')->rollBack();
            DB::purge('second');
            config(['database.redis.default.port' => 6379]);
            app()->forgetInstance('redis');
        }
        expect(array_column($system['services'], 'state', 'key'))->toMatchArray(['database' => 'working', 'queue' => 'down', 'exchange_rates' => 'down', 'pdf' => 'working'])
            ->and($took)->toBeGreaterThan(1.9)->toBeLessThan(5.5);
    });
});

describe('the timed work', function () {
    it('keeps the whole timetable, and how each one last went', function () {
        asSuperAdmin();
        // Not from the schedule that a test has in memory: a web request has none.
        expect(($this->system)()['timed'])->toBe([]);
        DB::table('timed_tasks')->insert(['key' => 'not:any-more', 'expression' => '0 0 * * *', 'timezone' => 'UTC']);

        $task = taskOf('account:purge');
        $task->exitCode = 0;
        event(new ScheduledTaskFinished($task, 1.0));
        $this->travel(1)->minutes();
        $task = taskOf('fetch_exchange_rates');
        event(new ScheduledTaskFailed($task, new RuntimeException('Secret')));

        $timed = array_column(($this->system)()['timed'], null, 'key');
        expect(array_keys($timed))->toBe(['account:purge', 'admin:close-expired-impersonations', 'analytics:prune', 'asset-reminders:announce', 'assistant:prune-photos', 'attachments:remind-expiring', 'auth:clear-resets', 'cards:close', 'fetch_exchange_rates', 'fetch_metal_prices', 'model:prune', 'notifications:run', 'queue:prune-failed', 'reports:prune-exports', 'scheduled:process', 'transactions:check-balances'])
            ->and($timed['account:purge'])->toBe(['key' => 'account:purge', 'every' => 'day', 'last_run_at' => '2026-12-31T22:30:00Z', 'last_result' => 'ok', 'next_run_at' => '2027-01-01T03:30:00Z'])
            ->and($timed['fetch_exchange_rates'])->toMatchArray(['every' => 'day', 'last_run_at' => '2026-12-31T22:31:00Z', 'last_result' => 'failed'])
            ->and($timed['scheduled:process'])->toBe(['key' => 'scheduled:process', 'every' => 'hour', 'last_run_at' => null, 'last_result' => null, 'next_run_at' => '2026-12-31T23:00:00Z'])
            ->and($timed['admin:close-expired-impersonations'])->toMatchArray(['every' => 'five_minutes', 'next_run_at' => '2026-12-31T22:35:00Z']);
    });

    it('writes what the scheduler really does', function () {
        $this->travelTo(Carbon::parse('2026-12-31 22:35', 'UTC'));
        // The command itself would run in another process, on another database.
        $task = taskOf('admin:close-expired-impersonations');
        foreach (['true' => 'ok', 'false' => 'failed'] as $program => $result) {
            $task->command = "{$program} artisan admin:close-expired-impersonations";
            $this->artisan('schedule:run');
            expect(TimedTask::query()->find('admin:close-expired-impersonations')->last_result)->toBe($result);
        }
        expect(TimedTask::query()->whereNotNull('last_run_at')->count())->toBe(1);
    });

    it('takes a run that was left out, because the last one was not over, for none', function () {
        $task = taskOf('account:purge');
        $task->skippedBecauseOverlapping = true;
        event(new ScheduledTaskFinished($task, 0.0));
        expect(TimedTask::query()->whereNotNull('last_run_at')->count())->toBe(0);
    });

    it('says a cron expression that is nothing usual as it is, in its own timezone', function () {
        $task = new TimedTask(['key' => 'x', 'expression' => '0 9 * * 5', 'timezone' => 'Africa/Cairo']);
        expect($task->every())->toBe('0 9 * * 5')->and($task->nextRunAt()->toIso8601ZuluString())->toBe('2027-01-01T07:00:00Z');
    });
});

it('never says whose it is, nor how the servers are set up', function () {
    $workspace = Tenants::workspace(attributes: ['name' => 'Secret home']);
    $account = Accounts::make($workspace, ['name' => 'Secret safe'], 7654321);
    Transactions::expense($workspace, $account, 98765, ['description' => 'Secret present']);
    fileRow($workspace->id, $workspace->owner_id, 10);
    config(['services.anthropic.key' => 'secret-key', 'mail.mailers.smtp.host' => 'secret-host', 'mail.from.address' => 'secret@example.test']);
    failedTask();
    $workspace->owner->notify(new VerifyEmailNotification('https://secret.test'));
    asSuperAdmin();

    $everything = panel()->getJson('/api/v1/admin/system')->assertOk()->getContent().panel()->getJson('/api/v1/admin/system/failed-tasks')->assertOk()->getContent();
    foreach (['secret', '7654321', '98765', $account->id, $workspace->id, $workspace->owner_id, $workspace->owner->email, '9.9.9', PHP_VERSION, gethostname(), (string) config('database.connections.pgsql.database')] as $secret) {
        expect(Str::lower($everything))->not->toContain(Str::lower((string) $secret));
    }
});
