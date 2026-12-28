<?php

namespace App\Modules\Categories\Actions;

use App\Modules\Categories\Models\Tag;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Support\Facades\DB;

/**
 * Deletes a tag and takes it off everything that carries it. TagPolicy says who may; the part of its answer that can
 * change until the tag is locked is asked again here: a tag in use needs `categories.manage`.
 */
final class DeleteTag
{
    public function __construct(private readonly WorkspaceContext $context, private readonly ActivityLogger $activity) {}

    public function handle(Tag $tag): void
    {
        DB::transaction(function () use ($tag): void {
            // SyncTags holds the tag while it writes a link, so no link comes in after this.
            $tag = Tag::query()->lockForUpdate()->findOrFail($tag->id);
            if ($tag->links()->exists()) {
                $this->context->authorize('categories.manage');
            }

            // Not how many links went: everybody reads this, and some may be on private rows.
            $tag->links()->delete();
            $this->activity->record('tag.deleted', $tag, ['name' => $tag->name]);
            $tag->delete();
        });
    }
}
