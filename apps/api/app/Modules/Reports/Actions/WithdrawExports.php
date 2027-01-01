<?php

namespace App\Modules\Reports\Actions;

use App\Modules\Reports\Models\ReportExport;
use App\Modules\Reports\Support\ExportTurns;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Takes the files of the other members back, because something in them has just been made private. Called inside the transaction that does that. The rows
 * stay, for the limits are counted from them, and say that nothing came of it: a new file is made with what there is to see by now.
 */
final class WithdrawExports
{
    public function __construct(private readonly ExportTurns $turns) {}

    /**
     * @param  string  $ownerId  whose private thing it is now: they still see it
     * @param  string|null  $report  a key of ReportFiles, when it can be in that one only
     */
    public function handle(string $ownerId, ?string $report = null): void
    {
        DB::transaction(function () use ($ownerId, $report): void {
            // Whoever asks for a file waits until this is over, and its job then reads what is private as private. One that is being made has read what was
            // there before: it waits for its row, and finds that it is not wanted any more (BuildExport).
            $this->turns->take();
            $exports = ReportExport::query()->where('user_id', '<>', $ownerId)->whereIn('status', [ReportExport::QUEUED, ReportExport::READY])
                ->when($report !== null, fn ($exports) => $exports->where('report', $report))->lockForUpdate()->orderBy('id')->get();
            ReportExport::query()->whereKey($exports->modelKeys())->update(['status' => ReportExport::FAILED, 'size' => null, 'expires_at' => null]);

            DB::afterCommit(fn () => $exports->each(self::delete(...)));
        });
    }

    /** It is decided by now, so this never fails. What stays behind is not given to anybody, and goes with its row (PruneExports). */
    private static function delete(ReportExport $export): void
    {
        try {
            $export->deleteFile() || throw new RuntimeException("The disk [{$export->disk}] did not delete a report.");
        } catch (Throwable $e) {
            report($e);
        }
    }
}
