<?php

namespace App\Modules\Operations\Support;

use App\Modules\Admin\Support\Platform;
use App\Modules\Ai\Models\AiJob;
use App\Modules\Ai\Support\AiBudget;
use App\Modules\Ai\Support\AiGateway;
use App\Modules\Operations\Models\FailedTask;
use App\Modules\Operations\Models\TimedTask;
use Closure;
use DateTimeInterface;
use Illuminate\Queue\RedisQueue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Laravel\Horizon\Contracts\SupervisorRepository;
use Throwable;

/**
 * How the platform itself is doing. Each part is asked for by itself and for two seconds at most: one that does not answer is
 * null, or a service that is `down`, and the rest is still told. No setting, version, host or address is in it; why something
 * is broken is in the log.
 */
final class SystemReport
{
    public const string WORKING = 'working';

    public const string WARNING = 'warning';

    public const string DOWN = 'down';

    public const string OFF = 'off';

    /** Seconds for one part. */
    private const int PATIENCE = 2;

    /** The feed runs every day. */
    private const int RATES_OLD_AFTER_DAYS = 2;

    /** One call without an answer says little about Claude: the model may have declined. */
    private const int CLAUDE_FAILURES = 3;

    public function __construct(
        private readonly Platform $platform,
        private readonly SupervisorRepository $supervisors,
        private readonly AiBudget $aiBudget,
    ) {}

    /** @return array<string, mixed> as `SystemReport` in the contract */
    public function now(): array
    {
        $processes = $this->attempt($this->processes(...));
        $waiting = $this->attempt($this->waiting(...));
        $mail = $this->ask($this->mail(...));

        return [
            'checked_at' => self::moment(now()),
            'queue' => ['waiting' => $waiting['waiting'] ?? null, 'oldest_seconds' => $waiting['oldest_seconds'] ?? null, 'workers' => array_sum($processes ?? [])],
            'failed' => $this->ask(fn (): array => [
                'count' => FailedTask::query()->count(),
                'oldest_at' => self::moment(FailedTask::query()->oldest('failed_at')->first(['failed_at'])?->failed_at),
            ]) ?? ['count' => null, 'oldest_at' => null],
            'emails' => ['today' => $mail['today'] ?? null, 'limit' => config('operations.mail_daily_limit')],
            'files' => $this->ask(fn (): array => array_map(intval(...), (array) DB::table('attachments')->selectRaw('coalesce(sum(size), 0) as bytes, count(*) as count')->first()))
                ?? ['bytes' => null, 'count' => null],
            'services' => [
                $this->service('database', $this->ask(fn (): array => [DB::scalar('select 1') === 1 ? self::WORKING : self::DOWN, null])),
                $this->service('queue', $waiting === null || $processes === null ? null : [$this->queueState($processes), null]),
                $this->service('mail', $mail === null ? null : [$mail['state'], $mail['last_at']]),
                $this->service('exchange_rates', $this->ask($this->rates(...))),
                $this->service('claude', $this->ask($this->claude(...))),
                $this->service('pdf', $this->attempt(fn (): array => [
                    Process::timeout(self::PATIENCE)->run([(string) config('kernel.pdf.typst'), '--version'])->successful() ? self::WORKING : self::DOWN, null,
                ])),
            ],
            'timed' => $this->ask(fn (): array => array_values(TimedTask::query()->orderBy('key')->get()->map(fn (TimedTask $task): array => [
                'key' => $task->key,
                'every' => $task->every(),
                'last_run_at' => self::moment($task->last_run_at),
                'last_result' => $task->last_result,
                'next_run_at' => self::moment($task->nextRunAt()),
            ])->all())) ?? [],
        ];
    }

    /** @return list<array{0: string, 1: string}> connection and queue of everything Horizon is told to work on */
    private function queues(): array
    {
        $queues = [];
        foreach ((array) config('horizon.defaults') as $supervisor) {
            foreach ((array) $supervisor['queue'] as $queue) {
                $queues[] = [(string) $supervisor['connection'], (string) $queue];
            }
        }

        return $queues;
    }

    /**
     * Tasks that could run now. One that waits for its next try, or that runs, is not among them.
     *
     * @return array{waiting: int, oldest_seconds: int|null}
     */
    private function waiting(): array
    {
        [$waiting, $oldest] = [0, null];
        foreach ($this->queues() as [$connection, $name]) {
            $queue = Queue::connection($connection);
            if (! $queue instanceof RedisQueue) {
                continue;
            }
            $waiting += $queue->pendingSize($name);
            // Horizon notes when a task was put in, also again; the framework's own note is of the first time.
            $next = json_decode((string) $queue->getConnection()->command('lindex', [$queue->getQueue($name), 0]), true);
            $since = $next['pushedAt'] ?? $next['createdAt'] ?? null;
            if (is_numeric($since)) {
                $oldest = max($oldest ?? 0, now()->getTimestamp() - (int) $since);
            }
        }

        return ['waiting' => $waiting, 'oldest_seconds' => $oldest];
    }

    /** @return array<string, int> processes at work, by `connection:queue`. Without Horizon there are none */
    private function processes(): array
    {
        $processes = [];
        foreach ($this->supervisors->all() as $supervisor) {
            foreach ($supervisor->status === 'running' ? (array) $supervisor->processes : [] as $queue => $count) {
                $processes[$queue] = ($processes[$queue] ?? 0) + (int) $count;
            }
        }

        return $processes;
    }

    /** @param  array<string, int>  $processes */
    private function queueState(array $processes): string
    {
        return match (true) {
            array_sum($processes) === 0 => self::DOWN,
            array_any($this->queues(), fn (array $queue): bool => ($processes[implode(':', $queue)] ?? 0) === 0) => self::WARNING,
            default => self::WORKING,
        };
    }

    /** @return array{today: int, state: string, last_at: string|null} */
    private function mail(): array
    {
        $last = DB::table('mail_days')->orderByDesc('day')->first();
        $today = $last?->day === now('UTC')->toDateString() ? (int) $last->sent : 0;
        $limit = config('operations.mail_daily_limit');

        return [
            'today' => $today,
            'last_at' => self::moment($last?->last_at),
            'state' => match (true) {
                // Nothing leaves this installation.
                in_array(config('mail.mailers.'.config('mail.default').'.transport'), ['log', 'array'], true) => self::OFF,
                $limit !== null && $today >= $limit => self::WARNING,
                // The mail service refused something after it took the last one.
                FailedTask::query()->when($last !== null, fn ($query) => $query->where('failed_at', '>', Carbon::parse($last?->last_at)->utc()))->latest('failed_at')->limit(20)->get()
                    ->contains(fn (FailedTask $task): bool => $task->reason() === FailedTask::MAIL) => self::WARNING,
                default => self::WORKING,
            },
        ];
    }

    /** @return array{0: string, 1: string|null} */
    private function rates(): array
    {
        // The rows of the feed have no workspace. The newest day of it, and when that was last fetched.
        $feed = DB::table('exchange_rates')->whereNull('workspace_id');
        $last = $feed->clone()->where('rate_on', $feed->clone()->select('rate_on')->orderByDesc('rate_on')->limit(1))->max('updated_at');

        return [$last !== null && Carbon::parse($last)->isAfter(now()->subDays(self::RATES_OLD_AFTER_DAYS)) ? self::WORKING : self::WARNING, self::moment($last)];
    }

    /** @return array{0: string, 1: string|null} */
    private function claude(): array
    {
        $last = AiJob::query()->where('status', AiJob::DONE)->max('created_at');
        $failures = AiJob::query()->where('status', AiJob::FAILED)->when($last !== null, fn ($query) => $query->where('created_at', '>', $last))->count();

        return [
            match (true) {
                ! AiGateway::isConfigured(), $this->aiBudget->pausedBecause() !== null => self::OFF,
                $failures >= self::CLAUDE_FAILURES => self::WARNING,
                default => self::WORKING,
            },
            self::moment($last),
        ];
    }

    /**
     * @param  array{0: string, 1: string|null}|null  $found  null when the check itself broke
     * @return array{key: string, state: string, last_at: string|null}
     */
    private function service(string $key, ?array $found): array
    {
        return ['key' => $key, 'state' => $found[0] ?? self::DOWN, 'last_at' => $found[1] ?? null];
    }

    /**
     * Something of the database, over all workspaces, for as long as the patience lasts.
     *
     * @template T
     *
     * @param  Closure(): T  $read
     * @return T|null
     */
    private function ask(Closure $read): mixed
    {
        return $this->attempt(fn () => $this->platform->across(fn () => DB::transaction(function () use ($read) {
            DB::statement('set local statement_timeout = '.self::PATIENCE * 1000);

            return $read();
        })));
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $read
     * @return T|null
     */
    private function attempt(Closure $read): mixed
    {
        try {
            return $read();
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    private static function moment(DateTimeInterface|string|null $moment): ?string
    {
        return $moment === null ? null : Carbon::parse($moment)->utc()->toIso8601ZuluString();
    }
}
