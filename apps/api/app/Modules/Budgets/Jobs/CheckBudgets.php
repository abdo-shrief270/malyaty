<?php

namespace App\Modules\Budgets\Jobs;

use App\Modules\Budgets\Actions\RaiseBudgetAlerts;
use App\Modules\Kernel\Concerns\WorkspaceAware;
use App\Modules\Kernel\Entitlements\ModuleGate;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Looks whether the budgets that a line counts for have reached a threshold. It waits a moment, and while one waits no second one for
 * the same comes in: an import of thousands of lines looks once for each category and month, and not for each line.
 */
final class CheckBudgets implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable, WorkspaceAware;

    private const int WAIT_SECONDS = 10;

    /** For when the queue loses one: the next line starts another after this. */
    public int $uniqueFor = 600;

    /**
     * @param  string  $month  Y-m, of the day of the line
     * @param  string|null  $ownerId  whose private spending it is, null for a shared one
     */
    public function __construct(
        string $workspaceId,
        public readonly string $month,
        public readonly ?string $ownerId,
        public readonly ?string $categoryId,
        public readonly ?string $projectId,
        public readonly ?string $costCenterId,
    ) {
        $this->captureWorkspace($workspaceId);
        $this->delay(self::WAIT_SECONDS);
    }

    public function uniqueId(): string
    {
        return implode(':', [$this->workspaceId, $this->month, $this->ownerId, $this->categoryId, $this->projectId, $this->costCenterId]);
    }

    public function handle(RaiseBudgetAlerts $raise, ModuleGate $modules): void
    {
        if ($modules->enabled('budgets')) {
            $raise->handle($this->month, $this->categoryId, $this->projectId, $this->costCenterId, $this->ownerId);
        }
    }
}
