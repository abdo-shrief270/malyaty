<?php

namespace App\Modules\Operations\Actions;

use App\Modules\Admin\Support\AdminAudit;
use App\Modules\Auth\Models\User;
use App\Modules\Operations\Models\FailedTask;
use Illuminate\Support\Facades\DB;

/** Forgets a failed task: it is not tried again. */
final class RemoveFailedTask
{
    public function __construct(private readonly AdminAudit $audit) {}

    public function handle(User $admin, string $uuid): void
    {
        DB::transaction(function () use ($admin, $uuid): void {
            $task = FailedTask::query()->where('uuid', $uuid)->lockForUpdate()->firstOrFail();
            $task->delete();
            $this->audit->record($admin, 'system.task_removed', changes: ['task' => $task->taskKey()]);
        });
    }
}
