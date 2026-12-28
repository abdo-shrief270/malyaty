<?php

namespace App\Modules\Categories\Actions;

use App\Modules\Categories\Models\Category;
use App\Modules\Categories\Support\CategoryTree;
use App\Modules\Kernel\Activity\ActivityLogger;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/** Puts the children of one parent, or the parents of one kind, in a new order. */
final class ReorderCategories
{
    public function __construct(private readonly CategoryTree $tree, private readonly ActivityLogger $activity) {}

    /**
     * @param  array<mixed>  $ids  every category of the group exactly once
     * @return Collection<int, Category> the group in its new order
     */
    public function handle(array $ids): Collection
    {
        return $this->tree->change(function () use ($ids): Collection {
            $ids = array_values($ids);
            $first = is_string($ids[0] ?? null) && Str::isUlid($ids[0]) ? Category::query()->find($ids[0]) : null;
            if ($first === null) {
                throw CategoryTree::invalid('ids', 'order_incomplete');
            }

            $group = Category::query()->inGroup($first->parent_id, $first->kind)->orderBy('sort')->orderBy('id')->get()->keyBy('id');
            $before = $group->keys()->all();
            if (count($ids) !== count($before) || array_filter($ids, fn (mixed $id) => ! is_string($id)) !== [] || array_diff($before, $ids) !== []) {
                throw CategoryTree::invalid('ids', 'order_incomplete');
            }

            $ordered = $group->sortBy(fn (Category $category) => array_search($category->id, $ids, true))->values();
            foreach ($ordered as $position => $category) {
                $category->update(['sort' => $position + 1]);
            }
            if ($ids !== $before) {
                $this->activity->record('category.reordered', $first->parent ?? $first, ['ids' => ['old' => $before, 'new' => $ids]]);
            }

            return $ordered;
        });
    }
}
