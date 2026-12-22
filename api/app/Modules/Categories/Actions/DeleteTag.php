<?php

namespace App\Modules\Categories\Actions;

use App\Modules\Categories\Models\Tag;
use App\Modules\Kernel\Activity\ActivityLogger;
use Illuminate\Support\Facades\DB;

/** Deletes a tag and takes it off everything that carries it (the links go with it by their foreign key). */
final class DeleteTag
{
    public function __construct(private readonly ActivityLogger $activity) {}

    public function handle(Tag $tag): void
    {
        DB::transaction(function () use ($tag): void {
            $this->activity->record('tag.deleted', $tag, ['name' => $tag->name]);
            $tag->delete();
        });
    }
}
