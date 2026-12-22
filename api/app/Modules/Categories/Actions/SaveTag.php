<?php

namespace App\Modules\Categories\Actions;

use App\Modules\Categories\Models\Tag;
use App\Modules\Categories\Support\CategoryTree;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/** Creates a tag of the acting member, or renames one. */
final class SaveTag
{
    public function __construct(private readonly WorkspaceContext $context, private readonly ActivityLogger $activity) {}

    public function handle(?Tag $tag, string $name): Tag
    {
        if (! Tag::isName($name)) {
            throw CategoryTree::invalid('name', 'tag_name_invalid', ['max' => Tag::MAX_LENGTH]);
        }

        try {
            return DB::transaction(function () use ($tag, $name): Tag {
                $created = $tag === null;
                $tag ??= new Tag(['created_by' => $this->context->userId()]);
                $tag->name = $name;
                if ($tag->isDirty()) {
                    $changes = $created ? ['name' => $tag->name] : ['name' => ActivityLogger::changes($tag)['name'] ?? $tag->name];
                    $tag->save();
                    $this->activity->record($created ? 'tag.created' : 'tag.updated', $tag, $changes);
                }

                return $tag;
            });
        } catch (UniqueConstraintViolationException) {
            // The index decides, so two requests at once cannot make the same tag twice.
            throw CategoryTree::invalid('name', 'tag_exists');
        }
    }
}
