<?php

namespace App\Modules\Reports\Actions;

use App\Modules\Attachments\Support\FileStore;
use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Reports\Files\CsvWriter;
use App\Modules\Reports\Files\Format;
use App\Modules\Reports\Files\PdfWriter;
use App\Modules\Reports\Files\ReportFiles;
use App\Modules\Reports\Files\XlsxWriter;
use App\Modules\Reports\Models\ReportExport;
use App\Modules\Tenancy\Models\WorkspaceMember;
use App\Modules\Tenancy\Support\PermissionResolver;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/** Makes the file somebody asked for, as the member they are by now: with the rights and the modules there are when it is made. */
final class BuildExport
{
    public function __construct(
        private readonly WorkspaceContext $context,
        private readonly PermissionResolver $permissions,
        private readonly ReportFiles $files,
        private readonly CsvWriter $csv,
        private readonly XlsxWriter $xlsx,
        private readonly PdfWriter $pdf,
    ) {}

    public function handle(ReportExport $export): void
    {
        $member = WorkspaceMember::query()->where('user_id', $export->user_id)->where('status', WorkspaceMember::ACTIVE)->with('role.permissions')->first();
        if ($export->status !== ReportExport::QUEUED) {
            return;
        }
        if ($member === null || User::query()->whereKey($export->user_id)->doesntExist()) {
            $this->fail($export);

            return;
        }
        $this->context->actingAs($export->user_id, $member->role->key, $this->permissions->for($member->role));

        $before = App::getLocale();
        App::setLocale($export->locale);
        try {
            $file = $this->files->get($export->report);
            // As it is by now: what it says and what is in it goes with the rights of now (ReportFile::question()).
            $export->params = $file->question($export->params);
            $table = $file->table($export->params, $export->format->lines());
            $this->store($export, match ($export->format) {
                Format::Csv => $this->csv->write($table),
                Format::Xlsx => $this->xlsx->write($table, $this->context->requireWorkspace()->baseCurrency()),
                Format::Pdf => $this->pdf->write($table),
            });
        } catch (ApiException) {
            // A right, a module or an account is gone since they asked. Trying again changes nothing.
            $this->fail($export);
        } finally {
            App::setLocale($before);
        }
    }

    /** Nothing came of it, and what there is of its file goes. What the disk keeps goes with the row (PruneExports). */
    public function fail(ReportExport $export): void
    {
        if ($this->change($export, ['status' => ReportExport::FAILED])) {
            $export->deleteFile();
        }
    }

    private function store(ReportExport $export, string $content): void
    {
        $disk = $export->disk ?? (string) config('attachments.disk');
        // In the folder of the workspace, which goes with it. A second try writes over what the first one left.
        $path = $export->path ?? FileStore::directory()."/{$export->workspace_id}/reports/".Str::random(40).'.'.$export->format->value;
        // Before there is a file, so that none is ever on the disk that no row knows. Not when it is not wanted any more.
        if (! $this->change($export, ['disk' => $disk, 'path' => $path, 'params' => json_encode($export->params, JSON_THROW_ON_ERROR)])) {
            return;
        }
        if (! Storage::disk($disk)->put($path, $content)) {
            throw new RuntimeException("The disk [{$disk}] did not store a report.");
        }

        // Only if it is still wanted: the account may be gone by now, or something in it private, and the file must not outlive that.
        $isKept = $this->change($export, ['status' => ReportExport::READY, 'size' => strlen($content), 'expires_at' => now()->addHours((int) config('reports.exports.hours'))]);
        if (! $isKept) {
            Storage::disk($disk)->delete($path);
        }
    }

    /**
     * While somebody waits for it. In one statement: it waits for whoever takes the file back at this moment, and then finds nothing.
     *
     * @param  array<string, mixed>  $values
     */
    private function change(ReportExport $export, array $values): bool
    {
        return ReportExport::query()->whereKey($export->id)->where('status', ReportExport::QUEUED)->update($values) === 1;
    }
}
