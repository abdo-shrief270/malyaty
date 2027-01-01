<?php

namespace App\Modules\Notifications\Jobs;

use App\Modules\Kernel\Concerns\WorkspaceAware;
use App\Modules\Notifications\Actions\Notify;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Actions\Notify from a listener: whatever goes wrong here never reaches the request or the job that raised the event. */
final class TellMembers implements ShouldQueue
{
    use Queueable, WorkspaceAware;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 300];

    /**
     * @param  string  $on  the day it is about, Y-m-d
     * @param  string|null  $except  the user who did it
     */
    public function __construct(
        string $workspaceId,
        public readonly string $type,
        public readonly string $subjectId,
        public readonly string $on,
        public readonly ?string $except = null,
    ) {
        $this->captureWorkspace($workspaceId);
    }

    public function handle(Notify $notify): void
    {
        $notify->handle($this->type, $this->subjectId, $this->on, $this->except);
    }
}
