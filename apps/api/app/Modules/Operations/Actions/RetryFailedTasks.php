<?php

namespace App\Modules\Operations\Actions;

use App\Modules\Admin\Support\AdminAudit;
use App\Modules\Auth\Models\User;
use App\Modules\Operations\Models\FailedTask;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Puts failed tasks into the queue again, as `queue:retry` does. The row is held until it is gone: who retries it at the same
 * time waits and does not find it any more, so it is queued once.
 */
final class RetryFailedTasks
{
    public const int AT_ONCE = 200;

    /** After so many that cannot be queued it is the queue that is broken, and not the tasks. */
    private const int GIVE_UP_AFTER = 3;

    public function __construct(private readonly AdminAudit $audit) {}

    public function one(User $admin, string $uuid): void
    {
        DB::transaction(function () use ($admin, $uuid): void {
            $task = FailedTask::query()->where('uuid', $uuid)->lockForUpdate()->firstOrFail();
            $this->queue($task);
            $this->audit->record($admin, 'system.task_retried', changes: ['task' => $task->taskKey()]);
        });
    }

    /**
     * The newest ones first.
     *
     * @return int how many were queued
     */
    public function all(User $admin): int
    {
        return DB::transaction(function () use ($admin): int {
            [$queued, $broken] = [0, 0];
            foreach (FailedTask::query()->orderByDesc('failed_at')->orderByDesc('id')->limit(self::AT_ONCE)->lockForUpdate()->get(['id', 'uuid']) as $task) {
                try {
                    $this->queue($task);
                    $queued++;
                } catch (Throwable $e) {
                    // Not thrown: those before it are queued already, and must not be found here again.
                    report($e);
                    if (++$broken === self::GIVE_UP_AFTER) {
                        break;
                    }
                }
            }
            if ($queued > 0) {
                $this->audit->record($admin, 'system.task_retried', changes: ['count' => $queued]);
            }

            return $queued;
        });
    }

    private function queue(FailedTask $task): void
    {
        Artisan::call('queue:retry', ['id' => [$task->uuid]]);
    }
}
