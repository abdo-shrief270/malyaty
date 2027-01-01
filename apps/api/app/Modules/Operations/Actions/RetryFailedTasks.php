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
        return DB::transaction(function () use ($admin): array {
            // Only what is taken is locked.
            [$ids, $skipped] = [[], 0];
            foreach (FailedTask::query()->orderByDesc('failed_at')->orderByDesc('id')->lazy(200) as $task) {
                $task->canRetry() ? $ids[] = $task->id : $skipped++;
            }

            [$queued, $broken] = [0, 0];
            foreach (FailedTask::query()->whereKey(array_slice($ids, 0, self::AT_ONCE))->orderByDesc('failed_at')->orderByDesc('id')->lockForUpdate()->get(['id', 'uuid']) as $task) {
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

            return ['retried' => $queued, 'left' => max(0, FailedTask::query()->count() - $skipped), 'skipped' => $skipped];
        });
    }

    private function queue(FailedTask $task): void
    {
        Artisan::call('queue:retry', ['id' => [$task->uuid]]);
    }
}
