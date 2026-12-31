<?php

namespace App\Modules\Attachments\Concerns;

use App\Modules\Attachments\Models\Attachment;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * For a model registered in Support\AttachableTypes. Read `attachments` only on records the user may see, and answer
 * them with AttachmentResource::ofRecord().
 *
 * @mixin Model
 *
 * @phpstan-ignore trait.unused
 */
trait HasAttachments
{
    /**
     * Oldest first.
     *
     * @return MorphMany<Attachment, $this>
     */
    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable')->orderBy('id');
    }
}
