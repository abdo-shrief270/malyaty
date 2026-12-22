<?php

namespace App\Modules\Categories\Actions;

use App\Modules\Categories\Models\Tag;
use App\Modules\Categories\Models\Taggable;
use App\Modules\Categories\Support\CategoryTree;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/**
 * Gives a row of another module exactly these tags. For the Actions of modules whose model uses Concerns\HasTags:
 *
 *     $this->syncTags->handle($transaction, $data['tag_ids']);
 *
 * The caller has checked that the member may change the row. A tag that is not in the bound workspace answers
 * `422 validation_failed` on `$field`, the same for "not there" and "not yours".
 */
final class SyncTags
{
    public function __construct(private readonly WorkspaceContext $context, private readonly ActivityLogger $activity) {}

    /**
     * @param  array<string>  $tagIds  an empty list takes every tag off
     * @return Collection<int, Tag> the tags the row has now, by name; also set as its `tags` relation
     */
    public function handle(Model $model, array $tagIds, string $field = 'tag_ids'): Collection
    {
        $type = $model->getMorphClass();
        if ($type === $model::class) {
            throw new LogicException($model::class.' needs an alias before it can have tags: Relation::morphMap([\'thing\' => Thing::class]) in its service provider.');
        }

        $wanted = array_values(array_unique($tagIds));

        return DB::transaction(function () use ($model, $type, $wanted, $field): Collection {
            // The row is of the bound workspace, and two changes of its tags take turns.
            $model->newQuery()->where($model->qualifyColumn('workspace_id'), $this->context->requireId('Tagging'))
                ->lock('for no key update')->findOrFail($model->getKey());

            $valid = array_filter($wanted, Str::isUlid(...));
            // Held until the end, so a tag cannot be deleted before its link is written.
            $tags = Tag::query()->whereKey($valid)->orderBy('name_key')->lock('for key share')->get();
            if ($tags->count() !== count($wanted)) {
                throw CategoryTree::invalid($field, 'tags_unknown');
            }

            $links = Taggable::query()->where('taggable_type', $type)->where('taggable_id', $model->getKey());
            $before = $links->clone()->pluck('tag_id')->sort()->values()->all();
            $after = $tags->pluck('id')->sort()->values()->all();
            if ($before !== $after) {
                $links->whereNotIn('tag_id', $after)->delete();
                foreach (array_diff($after, $before) as $tagId) {
                    Taggable::query()->create(['tag_id' => $tagId, 'taggable_type' => $type, 'taggable_id' => $model->getKey()]);
                }
                $this->activity->record($type.'.tags_changed', $model, ['tag_ids' => ['old' => $before, 'new' => $after]]);
            }

            $model->setRelation('tags', $tags);

            return $tags;
        });
    }
}
