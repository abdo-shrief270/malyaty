<?php

namespace App\Modules\Operations\Actions;

use App\Modules\Admin\Support\AdminAudit;
use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Http\Errors\ApiException;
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

    /** @throws ApiException `409 task_not_retryable` */
    public function one(User $admin, string $uuid): void
    {
        DB::transaction(function () use ($admin, $uuid): void {
            $task = FailedTask::query()->where('uuid', $uuid)->lockForUpdate()->firstOrFail();
            if (! $task->canRetry()) {
                throw ApiException::conflict('task_not_retryable', __('operations::errors.task_not_retryable'));
            }
            // Written first: what is in the queue cannot be taken back when this fails.
            $this->audit->record($admin, 'system.task_retried', changes: ['task' => $task->taskKey()]);
            $this->queue($task);
        });
    }

    /**
     * The newest ones first, without those that cannot be run again.
     *
     * @return array{retried: int, left: int, skipped: int} how many were queued, how many could be and were not, and how many cannot be run again
     */
    public function all(User $admin): array
    {
        [$ids, $skipped] = [[], 0];
        foreach (FailedTask::query()->orderByDesc('failed_at')->orderByDesc('id')->lazy(200) as $task) {
            $task->canRetry() ? $ids[] = $task->id : $skipped++;
        }

        return ['retried' => $this->several($admin, array_slice($ids, 0, self::AT_ONCE)), 'left' => max(0, FailedTask::query()->count() - $skipped), 'skipped' => $skipped];
    }

    /**
     * Not in one transaction: what the queue took cannot be taken back, so each that it took is out of the list at once, and the
     * line in the audit log is there before the first. It counts what is about to be tried, and is corrected at the end.
     *
     * @param  list<int>  $ids
     */
    private function several(User $admin, array $ids): int
    {
        if ($ids === []) {
            return 0;
        }
        $line = $this->audit->record($admin, 'system.task_retried', changes: ['count' => count($ids)]);

        [$queued, $broken] = [0, 0];
        foreach ($ids as $id) {
            try {
                $queued += $this->queueIfThere($id) ? 1 : 0;
            } catch (Throwable $e) {
                report($e);
                if (++$broken === self::GIVE_UP_AFTER) {
                    break;
                }
            }
        }
        // The answer is about the tasks, which are queued by now.
        rescue(fn () => match ($queued) {
            count($ids) => null,
            0 => $line->delete(),
            default => $line->update(['changes' => ['count' => $queued]]),
        });

        return $queued;
    }

    /** @return bool false when another request took it, or removed it, meanwhile */
    private function queueIfThere(int $id): bool
    {
        return DB::transaction(function () use ($id): bool {
            $task = FailedTask::query()->lockForUpdate()->find($id);
            if ($task !== null) {
                $this->queue($task);
            }

            return $task !== null;
        });
    }

    private function queue(FailedTask $task): void
    {
        Artisan::call('queue:retry', ['id' => [$task->uuid]]);
    }
}
