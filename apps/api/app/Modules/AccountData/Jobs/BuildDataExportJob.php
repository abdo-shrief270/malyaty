<?php

namespace App\Modules\AccountData\Jobs;

use App\Modules\AccountData\Actions\BuildDataExport;
use App\Modules\AccountData\Models\DataExport;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/** Builds one copy. It can take minutes, so it has a queue and a worker of its own (config/queue.php, config/horizon.php). */
final class BuildDataExportJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 2;

    /** Below `retry_after` of the connection, or a second worker would start the same copy. */
    public int $timeout = 840;

    public bool $failOnTimeout = true;

    public function __construct(public readonly string $exportId)
    {
        if (config('queue.default') === 'redis') {
            $this->onConnection('redis_long')->onQueue('long');
        }
    }

    public function handle(BuildDataExport $build): void
    {
        // Somebody tries it again after it failed: it begins anew, and is not stuck from the time it waited.
        DataExport::query()->whereKey($this->exportId)->where('status', DataExport::FAILED)->update(['status' => DataExport::QUEUED, 'created_at' => now()]);

        // The user may have asked for another one since. Then this one is gone.
        $export = DataExport::query()->find($this->exportId);
        if ($export !== null && $export->status === DataExport::QUEUED) {
            $build->handle($export);
        }
    }

    public function failed(?Throwable $e): void
    {
        DataExport::query()->whereKey($this->exportId)->where('status', DataExport::QUEUED)->update(['status' => DataExport::FAILED]);
    }
}
