<?php

namespace App\Modules\Attachments\Actions;

use App\Modules\Attachments\Models\Attachment;
use App\Modules\Attachments\Rules\AttachableFile;
use App\Modules\Attachments\Support\AttachableTypes;
use App\Modules\Attachments\Support\FileInspector;
use App\Modules\Attachments\Support\FileName;
use App\Modules\Attachments\Support\FileStore;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Entitlements\Quota;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use SplFileInfo;

/**
 * Attaches a file to a record. The caller has checked that the user may change the record.
 *
 * The file is stored first and outside the transaction, so a slow disk holds no locks. The row, the used storage and
 * the log entry are then written together; when that fails, also later in a transaction of the caller, the file goes
 * again. So a crash can leave a file without a row, but never a row without its file or a wrong count.
 */
final class AddAttachment
{
    public function __construct(
        private readonly WorkspaceContext $context,
        private readonly AttachableTypes $types,
        private readonly FileInspector $inspector,
        private readonly FileStore $files,
        private readonly Quota $quota,
        private readonly ActivityLogger $activity,
    ) {}

    /**
     * @param  string  $kind  one of Attachment::KINDS
     * @param  string|null  $expiresOn  Y-m-d, in the workspace's timezone
     *
     * @throws ApiException `422 validation_failed`, `429 quota_exceeded` or `503 service_unavailable`
     */
    public function handle(Model $record, SplFileInfo $file, string $originalName, string $kind, string $uploadedBy, ?string $expiresOn = null): Attachment
    {
        $alias = $this->types->aliasOf($record);
        $type = $this->inspector->type($file->getPathname(), $originalName);
        $problem = AttachableFile::problem($file, $originalName);
        if ($problem !== null || $type === null) {
            throw self::refused('file', (string) $problem);
        }

        $size = (int) $file->getSize();
        $this->ensureRoom($size);
        $stored = $this->files->put($file->getPathname(), $this->context->requireId('Storing an attachment'), $type);

        return DB::transaction(function () use ($record, $alias, $type, $size, $stored, $originalName, $kind, $uploadedBy, $expiresOn): Attachment {
            DB::afterRollBack(fn () => $this->files->delete($stored['disk'], $stored['path']));

            // Held until the end, so the record cannot be deleted for good in between and leave this file behind.
            if ($record->newQuery()->whereKey($record->getKey())->sharedLock()->first([$record->getKeyName()]) === null) {
                throw self::recordUnknown();
            }
            $this->quota->consume('storage_bytes', $size);

            $attachment = new Attachment([
                ...$stored,
                'attachable_type' => $alias,
                'attachable_id' => $record->getKey(),
                'kind' => $kind,
                'original_name' => FileName::clean($originalName),
                'mime' => $type->value,
                'size' => $size,
                'expires_on' => $expiresOn,
                'uploaded_by' => $uploadedBy,
            ]);
            $attachment->setRelation('attachable', $record);
            $attachment->save();

            $this->activity->record('attachment.added', $attachment, [
                ...$attachment->only(['attachable_type', 'attachable_id', 'kind', 'original_name', 'size', 'expires_on']),
            ]);

            return $attachment;
        });
    }

    /**
     * Refuses a file the plan has no room for before it is written to the disk. Only the quota knows everything that is
     * stored, so the file is counted and the count rolled back, which also lets go of the counter's lock at once. The
     * count that decides is the one in handle().
     */
    private function ensureRoom(int $size): void
    {
        DB::beginTransaction();
        try {
            $this->quota->consume('storage_bytes', $size);
        } finally {
            DB::rollBack();
        }
    }

    /** The one answer for a record that is not there and one the user may not know about. */
    public static function recordUnknown(): ApiException
    {
        return self::refused('attachable_id', (string) __('attachments::validation.record_unknown'));
    }

    private static function refused(string $field, string $message): ApiException
    {
        return ApiException::unprocessable('validation_failed', details: ['fields' => [$field => [$message]]]);
    }
}
