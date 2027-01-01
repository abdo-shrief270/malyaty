<?php

namespace App\Modules\Reports\Actions;

use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Reports\Files\Format;
use App\Modules\Reports\Files\ReportFiles;
use App\Modules\Reports\Jobs\BuildExportJob;
use App\Modules\Reports\Models\ReportExport;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Support\Facades\DB;

/** Asks for a report as a file, for the acting member and in the language of the app. */
final class RequestExport
{
    public function __construct(private readonly WorkspaceContext $context, private readonly ReportFiles $files, private readonly ActivityLogger $activity) {}

    /**
     * @param  string  $report  a key of ReportFiles
     * @param  array<string, mixed>  $data  the question, which has passed the rules of the report
     *
     * @throws ApiException when the member may not have the report
     * @throws ThrottleRequestsException `429`
     */
    public function handle(string $report, array $data, Format $format): ReportExport
    {
        $file = $this->files->get($report);
        $params = $file->question($data);

        return DB::transaction(function () use ($file, $report, $params, $format): ReportExport {
            // They take turns, so two clicks make one file and nobody gets past the limit.
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['exports:'.$this->context->requireId('Asking for a file')]);

            $asked = ['user_id' => (string) $this->context->userId(), 'report' => $report, 'format' => $format, 'locale' => app()->getLocale()];
            $waiting = ReportExport::query()->where($asked)->where('status', ReportExport::QUEUED)->get()
                ->first(fn (ReportExport $export): bool => $export->state() === ReportExport::QUEUED && $export->params == $params);
            if ($waiting !== null) {
                return $waiting;
            }
            $this->refuseTooMany($asked['user_id']);

            $export = ReportExport::query()->create([...$asked, 'params' => $params, 'name' => $file->name($params), 'status' => ReportExport::QUEUED]);
            // Not what it is about: the log is read by others, and the names and days of a question can say something.
            $this->activity->record('report.exported', $export, ['report' => $report, 'format' => $format->value]);
            $job = new BuildExportJob($export->id);
            DB::afterCommit(fn () => dispatch($job));

            return $export;
        });
    }

    /** Counted from the rows, which are kept for longer than this looks back. What is rolled back was never asked for. */
    private function refuseTooMany(string $userId): void
    {
        foreach ([
            [ReportExport::query()->where('user_id', $userId), (int) config('reports.exports.per_hour'), 3600],
            [ReportExport::query(), (int) config('reports.exports.per_day'), 86400],
        ] as [$exports, $most, $seconds]) {
            /** @var Builder<ReportExport> $exports */
            $first = $exports->where('created_at', '>', now()->subSeconds($seconds))->latest()->latest('id')->skip($most - 1)->first();
            if ($first !== null) {
                throw new ThrottleRequestsException(headers: ['Retry-After' => max(1, (int) ceil(now()->diffInSeconds($first->created_at->addSeconds($seconds))))]);
            }
        }
    }
}
