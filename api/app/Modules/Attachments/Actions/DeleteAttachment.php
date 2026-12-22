<?php

namespace App\Modules\Attachments\Actions;

use App\Modules\Attachments\Models\Attachment;
use App\Modules\Attachments\Support\FileStore;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Entitlements\Quota;
use App\Modules\Kernel\Http\Errors\ApiException;
use Illuminate\Support\Facades\DB;

/**
 * Deletes one file for good and gives its storage back. The file itself goes once the database has committed, so a
 * rollback never leaves a row without its file.
 */
final class DeleteAttachment
{
    public function __construct(
        private readonly FileStore $files,
        private readonly Quota $quota,
        private readonly ActivityLogger $activity,
    ) {}

    /**
     * @throws ApiException `404 not_found` when somebody else deleted it first
     */
    public function handle(Attachment $attachment): void
    {
        DB::transaction(function () use ($attachment): void {
            // Counts the row it really deleted: of two requests at once, only one gives the storage back.
            if (Attachment::query()->whereKey($attachment->id)->delete() !== 1) {
                throw ApiException::notFound();
            }
            $this->quota->release('storage_bytes', $attachment->size);
            $this->activity->record('attachment.deleted', $attachment, $attachment->only(['attachable_type', 'attachable_id', 'kind', 'original_name', 'size']));

            DB::afterCommit(fn () => $this->files->delete($attachment->disk, $attachment->path));
        });
    }
}
