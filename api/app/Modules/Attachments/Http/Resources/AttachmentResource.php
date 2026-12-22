<?php

namespace App\Modules\Attachments\Http\Resources;

use App\Modules\Attachments\Models\Attachment;
use App\Modules\Attachments\Support\DownloadLink;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * `Attachment` in the contract, here and inside the records of other modules. It hands out a link to the file, so
 * build it only for a user who may see the record.
 *
 * @mixin Attachment
 */
final class AttachmentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $link = DownloadLink::to($this->resource);

        return [
            'id' => $this->id,
            'attachable_type' => $this->attachable_type,
            'attachable_id' => $this->attachable_id,
            'kind' => $this->kind,
            'original_name' => $this->original_name,
            'mime' => $this->mime,
            'size' => $this->size,
            'expires_on' => $this->expires_on,
            'uploaded_by' => $this->uploaded_by,
            'created_at' => $this->created_at->toIso8601ZuluString(),
            'download_url' => $link['url'],
            'download_url_expires_at' => $link['expires_at']->toIso8601ZuluString(),
        ];
    }

    /**
     * The files of a record with the HasAttachments trait, for that module's own resource. Empty for a member whose
     * role lacks `attachments.view`. The caller has checked that the member may see the record; for a list of records
     * it loads the `attachments` relation first.
     */
    public static function ofRecord(Model $record): AnonymousResourceCollection
    {
        return self::collection(app(WorkspaceContext::class)->can('attachments.view') ? $record->getRelationValue('attachments') : []);
    }
}
