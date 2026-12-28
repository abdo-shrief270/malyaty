<?php

namespace App\Modules\Categories\Actions;

use App\Modules\Categories\Models\Category;
use App\Modules\Categories\Support\CategoryTree;
use App\Modules\Categories\Support\CategoryUsage;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Http\Errors\ApiException;

/**
 * Changes a category: its name and looks, its place in the tree, its kind, or whether it is archived. Archiving a
 * parent archives its children; restoring a parent restores only the parent.
 */
final class UpdateCategory
{
    public function __construct(
        private readonly CategoryTree $tree,
        private readonly CategoryUsage $usage,
        private readonly ActivityLogger $activity,
    ) {}

    /**
     * @param  array{name?: string, kind?: string, parent_id?: string|null, icon?: string|null, color?: string|null, budget_group?: string|null, is_archived?: bool}  $data  only what changes
     */
    public function handle(Category $category, array $data): Category
    {
        return $this->tree->change(function () use ($category, $data): Category {
            $category = Category::query()->findOrFail($category->id);
            $parentId = array_key_exists('parent_id', $data) ? $data['parent_id'] : $category->parent_id;
            $kind = $data['kind'] ?? $category->kind;
            $archived = $data['is_archived'] ?? $category->is_archived;

            $moves = $parentId !== $category->parent_id;
            if ($category->isSystem() && ($moves || $kind !== $category->kind || $archived)) {
                throw ApiException::unprocessable('system_category_is_fixed', __('categories::errors.system_category_is_fixed'));
            }

            if ($moves && $parentId !== null) {
                $this->ensureCanGoInto($category, $parentId, $kind);
            }
            if ($kind !== $category->kind) {
                $this->ensureKindCanChange($category, $moves);
            }
            if ($kind !== Category::EXPENSE && ($data['budget_group'] ?? null) !== null) {
                throw CategoryTree::invalid('budget_group', 'budget_group_of_income');
            }
            if (! $archived && $category->is_archived && ! $moves && $category->parent?->is_archived === true) {
                throw ApiException::conflict('category_parent_archived', __('categories::errors.category_parent_archived'));
            }

            $archives = $archived && ! $category->is_archived;
            if ($moves || $kind !== $category->kind) {
                $category->sort = $this->tree->nextSort($parentId, $kind);
            }
            $category->fill([...$data, 'kind' => $kind, 'parent_id' => $parentId]);
            if ($kind !== Category::EXPENSE) {
                $category->budget_group = null;
            }

            if ($category->isDirty()) {
                $changes = ActivityLogger::changes($category);
                $category->unsetRelation('parent')->save();
                if ($archives) {
                    $children = Category::query()->where('parent_id', $category->id)->where('is_archived', false);
                    $changes['children_archived'] = $children->pluck('id')->all();
                    $children->update(['is_archived' => true]);
                }
                $this->activity->record('category.updated', $category, $changes);
            }

            return $category;
        });
    }

    private function ensureCanGoInto(Category $category, string $parentId, string $kind): void
    {
        if ($parentId === $category->id) {
            throw CategoryTree::invalid('parent_id', 'parent_is_self');
        }
        if ($category->children()->exists()) {
            throw CategoryTree::invalid('parent_id', 'parent_of_children');
        }
        $this->tree->parent($parentId, $kind);
    }

    /** What is recorded as an expense does not become income because its category changed. */
    private function ensureKindCanChange(Category $category, bool $moves): void
    {
        if ($category->parent_id !== null && ! $moves) {
            throw CategoryTree::invalid('kind', 'kind_of_parent');
        }
        if ($category->children()->exists()) {
            throw ApiException::conflict('category_has_children', __('categories::errors.category_has_children'));
        }

        // Holds the row, so nothing new can point at it until this is done.
        Category::query()->lockForUpdate()->findOrFail($category->id);
        if ($this->usage->isUsed($category)) {
            throw ApiException::conflict('category_in_use', __('categories::errors.category_kind_in_use'));
        }
    }
}
