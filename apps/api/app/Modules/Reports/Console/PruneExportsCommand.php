<?php

namespace App\Modules\Reports\Console;

use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Reports\Actions\PruneExports;
use App\Modules\Reports\Models\ReportExport;
use Illuminate\Console\Command;

/** Scheduled every night. */
final class PruneExportsCommand extends Command
{
    protected $signature = 'reports:prune-exports';

    protected $description = 'Delete the files of reports whose day is over';

    public function handle(WorkspaceContext $context, PruneExports $prune): int
    {
        $workspaces = $context->withoutTenancy(fn () => ReportExport::query()->distinct()->pluck('workspace_id'));
        $deleted = $workspaces->sum(fn (string $id): int => $context->runAs($id, fn (): int => $prune->handle()));
        $this->components->info("{$deleted} file(s) of reports deleted.");

        return self::SUCCESS;
    }
}
