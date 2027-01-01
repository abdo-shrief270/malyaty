<?php

namespace App\Modules\Reports\Jobs;

use App\Modules\Kernel\Concerns\WorkspaceAware;
use App\Modules\Kernel\Queue\GoesStale;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Kernel\Tenancy\WorkspaceResolver;
use App\Modules\Reports\Actions\BuildExport;
use App\Modules\Reports\Models\ReportExport;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** Somebody waits for it, so a second try comes soon and is the last one. */
final class BuildExportJob implements GoesStale, ShouldQueue
{
    use Queueable, WorkspaceAware;

    public int $tries = 2;

    public int $backoff = 5;

    public function __construct(private readonly string $exportId)
    {
        $this->captureWorkspace();
    }

    /** The person was told that it did not work, and asks for the file again in the report. */
    public static function freshFor(): int
    {
        return 0;
    }

    public function handle(BuildExport $build): void
    {
        // The account or the workspace is gone when there is none.
        $export = ReportExport::query()->find($this->exportId);
        if ($export !== null) {
            $build->handle($export);
        }
    }

    /** Also when the worker stopped it for taking too long. */
    public function failed(?Throwable $e): void
    {
        $workspace = app(WorkspaceResolver::class)->find($this->workspaceId);
        if ($workspace !== null) {
            app(WorkspaceContext::class)->runAs($workspace, function (): void {
                $export = ReportExport::query()->find($this->exportId);
                if ($export !== null) {
                    app(BuildExport::class)->fail($export);
                }
            });
        }
    }
}
