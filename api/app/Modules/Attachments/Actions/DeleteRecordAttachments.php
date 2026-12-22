<?php

namespace App\Modules\Attachments\Actions;

use App\Modules\Attachments\Models\Attachment;
use App\Modules\Attachments\Support\AttachableTypes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Facades\DB;

/**
 * Deletes every file of a record that is about to be deleted for good. The record's module calls it inside its own
 * transaction, before it deletes the record:
 *
 *     DB::transaction(function () use ($due) {
 *         $this->deleteAttachments->handle($due);
 *         $due->forceDelete();
 *     });
 *
 * Not for a soft delete: the record can come back, and its files with it.
 */
final class DeleteRecordAttachments
{
    public function __construct(private readonly AttachableTypes $types, private readonly DeleteAttachment $delete) {}

    /**
     * @return int how many files there were
     */
    public function handle(Model $record): int
    {
        $alias = $this->types->aliasOf($record);

        return DB::transaction(function () use ($record, $alias): int {
            // Waits for uploads to this record that are under way, and holds off new ones until the record is gone. A
            // record in the bin is found too: it is the one most often deleted for good.
            $record->newQuery()
                ->withoutGlobalScope(SoftDeletingScope::class)
                ->whereKey($record->getKey())
                ->lockForUpdate()
                ->first([$record->getKeyName()]);

            // Locked, so a file somebody deletes at this moment is simply not among them.
            $attachments = Attachment::query()
                ->where('attachable_type', $alias)
                ->where('attachable_id', $record->getKey())
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            foreach ($attachments as $attachment) {
                $attachment->setRelation('attachable', $record);
                $this->delete->handle($attachment);
            }

            return $attachments->count();
        });
    }
}
