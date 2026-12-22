<?php

namespace App\Modules\Attachments\Models;

use App\Modules\Attachments\Support\AttachableTypes;
use App\Modules\Kernel\Concerns\BelongsToWorkspace;
use App\Modules\Kernel\Concerns\HasUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;

/**
 * One file on a record of another module (docs/02-data-model.md §C). Written only by this module's Actions.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $attachable_type the alias from Support\AttachableTypes
 * @property string $attachable_id
 * @property string $kind
 * @property string $disk
 * @property string $path
 * @property string $original_name for display only
 * @property string $mime
 * @property int $size bytes
 * @property string|null $expires_on Y-m-d, in the workspace's timezone
 * @property string|null $reminded_for the `expires_on` the reminder was raised for
 * @property string $uploaded_by
 * @property Carbon $created_at
 * @property-read Model|null $attachable
 */
class Attachment extends Model
{
    use BelongsToWorkspace, HasUlid;

    public const array KINDS = ['receipt', 'contract', 'warranty', 'invoice', 'statement', 'other'];

    protected $fillable = ['attachable_type', 'attachable_id', 'kind', 'disk', 'path', 'original_name', 'mime', 'size', 'expires_on', 'uploaded_by'];

    /** Where a file lies is nobody's business outside this module. */
    protected $hidden = ['disk', 'path'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['size' => 'integer'];
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function attachable(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * The activity log keeps an entry about a private row for its owner only (Kernel ActivityLogger). A file is as
     * private as its record; when the record cannot be found, it counts as private too.
     */
    public function isPrivate(): bool
    {
        $record = $this->record();

        return $record === null || (method_exists($record, 'isPrivate') && $record->isPrivate());
    }

    /** Read by the activity log together with isPrivate(). */
    public function getOwnerUserIdAttribute(): ?string
    {
        $owner = $this->record()?->getAttribute('owner_user_id');

        return is_string($owner) ? $owner : null;
    }

    private function record(): ?Model
    {
        return $this->relationLoaded('attachable') || app(AttachableTypes::class)->has($this->attachable_type) ? $this->attachable : null;
    }
}
