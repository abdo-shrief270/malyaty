<?php

namespace App\Modules\Categories\Actions;

use App\Modules\Categories\Models\Category;
use App\Modules\Categories\Support\CategoryTree;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Tenancy\WorkspaceContext;

/** Adds a category of the acting member at the end of its group. */
final class CreateCategory
{
    public function __construct(
        private readonly CategoryTree $tree,
        private readonly WorkspaceContext $context,
        private readonly ActivityLogger $activity,
    ) {}

    /**
     * @param  array{name: string, kind?: string|null, parent_id?: string|null, icon?: string|null, color?: string|null, budget_group?: string|null}  $data  without a parent, `kind` is needed
     */
    public function handle(array $data): Category
    {
        return $this->tree->change(function () use ($data): Category {
            if (Category::query()->count() >= Category::MAX_PER_WORKSPACE) {
                throw ApiException::conflict(
                    'category_limit_reached',
                    __('categories::errors.category_limit_reached', ['limit' => Category::MAX_PER_WORKSPACE]),
                    ['limit' => Category::MAX_PER_WORKSPACE],
                );
            }

            $parentId = $data['parent_id'] ?? null;
            $kind = $data['kind'] ?? null;
            $parent = $parentId === null ? null : $this->tree->parent($parentId, $kind);
            $kind ??= $parent->kind ?? throw ApiException::unprocessable('validation_failed', details: ['fields' => ['kind' => [__('validation.required', ['attribute' => 'kind'])]]]);

            $budgetGroup = array_key_exists('budget_group', $data) ? $data['budget_group'] : $parent?->budget_group;
            if ($budgetGroup !== null && $kind !== Category::EXPENSE) {
                throw CategoryTree::invalid('budget_group', 'budget_group_of_income');
            }

            $category = Category::query()->create([
                'parent_id' => $parent?->id,
                'kind' => $kind,
                'name' => $data['name'],
                'icon' => $data['icon'] ?? null,
                'color' => $data['color'] ?? null,
                'budget_group' => $budgetGroup,
                'sort' => $this->tree->nextSort($parent?->id, $kind),
                'created_by' => $this->context->userId(),
            ]);
            $this->activity->record('category.created', $category, ['name' => $category->name, 'kind' => $kind, 'parent_id' => $parent?->id]);

            return $category;
        });
    }
}
