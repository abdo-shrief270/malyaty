<?php

namespace App\Modules\Attachments\Console;

use App\Modules\Attachments\Models\Attachment;
use App\Modules\Attachments\Support\FileStore;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Console\Command;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;

/**
 * Deletes files no row points at: what a crash between storing and saving, a disk that was down during a delete, or a
 * workspace that was removed for good leaves behind. Files of the last day are left alone, their upload may be running.
 *
 * Run by hand and not scheduled: pointed at a disk that another database also uses, it would delete that one's files.
 */
final class PruneFilesCommand extends Command
{
    protected $signature = 'attachments:prune-files {--dry-run : Only say what would be deleted}';

    protected $description = 'Delete attachment files that no attachment points at any more';

    public function handle(WorkspaceContext $context, FileStore $files): int
    {
        $diskName = (string) config('attachments.disk');
        $disk = Storage::disk($diskName);
        $found = 0;

        foreach ($disk->directories(FileStore::directory()) as $folder) {
            $workspaceId = basename($folder);
            if (preg_match('/^[0-9a-z]{26}$/', $workspaceId) !== 1) {
                continue;
            }

            $context->runAs($workspaceId, function () use ($disk, $diskName, $folder, $files, &$found): void {
                foreach (array_chunk($this->settledFiles($disk, $folder), 500) as $paths) {
                    // Whatever disk the row names: after a change of the setting, two names can stand for one place.
                    $known = Attachment::query()->whereIn('path', $paths)->pluck('path')->all();
                    foreach (array_diff($paths, $known) as $path) {
                        $found++;
                        $this->line($path);
                        if (! $this->option('dry-run')) {
                            $files->delete($diskName, $path);
                        }
                    }
                }
            });
        }

        $this->components->info($found.($this->option('dry-run') ? ' file(s) would be deleted.' : ' file(s) deleted.'));

        return self::SUCCESS;
    }

    /**
     * @return list<string>
     */
    private function settledFiles(FilesystemAdapter $disk, string $folder): array
    {
        $before = now()->subDay()->getTimestamp();
        $paths = [];
        // One listing with the times in it: asking for each file's time would be a request per file on a bucket.
        foreach ($disk->getDriver()->listContents($folder, true) as $file) {
            // A file whose age the disk does not tell counts as new.
            if ($file->isFile() && ($file->lastModified() ?? PHP_INT_MAX) < $before) {
                $paths[] = $file->path();
            }
        }

        return $paths;
    }
}
