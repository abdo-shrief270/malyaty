<?php

namespace App\Modules\Categories\Concerns;

use App\Modules\Categories\Models\Tag;
use App\Modules\Categories\Models\Taggable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphToMany;

/**
 * For a tenant model of another module that can carry tags. The module also gives the model an alias in the morph map
 * (`Relation::morphMap(['transaction' => Transaction::class])` in its service provider), because the alias and not
 * the class name is what the database keeps. Tags are changed with Actions\SyncTags, never through the relation.
 *
 * @mixin Model
 */
trait HasTags
{
    public static function bootHasTags(): void
    {
        // The link has no foreign key to the row, so it goes here. A soft-deleted row keeps its tags.
        static::deleted(function (Model $model): void {
            if (! method_exists($model, 'isForceDeleting') || $model->isForceDeleting()) {
                Taggable::query()->where('taggable_type', $model->getMorphClass())->where('taggable_id', $model->getKey())->delete();
            }
        });
    }

    /**
     * @return MorphToMany<Tag, $this>
     */
    public function tags(): MorphToMany
    {
        return $this->morphToMany(Tag::class, 'taggable')->orderBy('tags.name_key');
    }

    /**
     * Rows that carry at least one of these tags.
     *
     * @param  Builder<static>  $query
     * @param  array<string>  $tagIds
     */
    public function scopeTaggedWith(Builder $query, array $tagIds): void
    {
        $query->whereHas('tags', fn (Builder $tags) => $tags->whereKey($tagIds));
    }
}
