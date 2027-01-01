<?php

namespace App\Modules\Categories\Actions;

use App\Modules\Categories\Models\Category;
use App\Modules\Categories\Support\CategoryTree;
use App\Modules\Categories\Support\SystemCategories;
use App\Modules\Kernel\Activity\ActivityLogger;

/**
 * The category of the bound workspace in which the app records something itself, by its key
 * (Support\SystemCategories). Created in the language of the workspace when it is missing. For the other modules:
 *
 *     $category = $this->systemCategory->handle(SystemCategories::CARD_INTEREST);
 */
final class EnsureSystemCategory
{
    public function __construct(
        private readonly SystemCategories $system,
        private readonly CategoryTree $tree,
        private readonly ActivityLogger $activity,
    ) {}

    public function handle(string $key): Category
    {
        $definition = $this->system->get($key);

        return $this->find($key) ?? $this->tree->change(function () use ($key, $definition): Category {
            // Somebody else may have made it while this one waited for its turn.
            if (($existing = $this->find($key)) !== null) {
                return $existing;
            }

            $parentId = $definition->parent === null ? null : $this->handle($definition->parent)->id;
            $category = Category::query()->create([
                'parent_id' => $parentId,
                'kind' => $definition->kind,
                'name' => (string) __($definition->name, locale: $this->tree->workspace()->locale),
                'icon' => $definition->icon,
                'color' => $definition->color,
                'budget_group' => $definition->budgetGroup,
                'system_key' => $key,
                'sort' => $this->tree->nextSort($parentId, $definition->kind),
            ]);
            // The app made it, and everybody reads this: a name would say who lent or paid from an account only they see.
            $this->activity->record('category.created', $category, ['name' => $category->name, 'system_key' => $key], withoutActor: true);

            return $category;
        });
    }

    private function find(string $key): ?Category
    {
        return Category::query()->where('system_key', $key)->first();
    }
}
