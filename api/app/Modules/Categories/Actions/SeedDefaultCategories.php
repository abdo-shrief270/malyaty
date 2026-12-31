<?php

namespace App\Modules\Categories\Actions;

use App\Modules\Categories\Models\Category;
use App\Modules\Categories\Models\CategorySeed;
use App\Modules\Categories\Support\CategoryTree;
use App\Modules\Categories\Support\DefaultCategories;
use App\Modules\Categories\Support\SystemCategories;
use App\Modules\Kernel\Activity\ActivityLogger;
use Illuminate\Support\Arr;

/**
 * Gives the bound workspace its default categories, in the language of the workspace. Only once: the workspace is
 * marked (Models\CategorySeed), so people who delete every default category do not get them back. A workspace that has
 * categories of its own before that keeps exactly those. Later calls add missing system categories and nothing else.
 */
final class SeedDefaultCategories
{
    public function __construct(
        private readonly SystemCategories $system,
        private readonly CategoryTree $tree,
        private readonly ActivityLogger $activity,
    ) {}

    /** @return int how many categories were added */
    public function handle(): int
    {
        return $this->tree->change(function (): int {
            $workspace = $this->tree->workspace();
            $seeded = CategorySeed::query()->exists();
            $everything = ! $seeded && Category::query()->whereNull('system_key')->doesntExist();
            $rows = $this->missing($workspace->type, $workspace->persona, $workspace->locale, $everything);
            if (! $seeded) {
                CategorySeed::query()->create();
            }
            if ($rows === []) {
                return 0;
            }

            // In one statement: this runs for every new workspace, and model events would only fill what is here.
            Category::query()->insert(array_map(fn (Category $category) => $category->getAttributes(), $rows));
            // One entry for the whole set. The log needs a row to point at, so it names the first.
            $this->activity->record('category.defaults_added', $rows[0], ['count' => count($rows), 'locale' => $workspace->locale]);

            return count($rows);
        });
    }

    /**
     * @param  bool  $everything  false for the system categories alone
     * @return list<Category> unsaved, each parent before its children
     */
    private function missing(string $workspaceType, string $persona, string $locale, bool $everything): array
    {
        $systemIds = Category::query()->whereNotNull('system_key')->pluck('id', 'system_key')->all();
        $lastSort = (int) Category::query()->max('sort');

        $rows = [];
        foreach (DefaultCategories::for($workspaceType, $persona) as $kind => $parents) {
            foreach (array_keys($parents) as $position => $key) {
                $parentId = $systemIds[$key] ?? null;
                if ($parentId === null) {
                    if (! $everything && $this->system->find($key) === null) {
                        continue;
                    }
                    $rows[] = $parent = $this->make($key, $kind, $parents[$key], null, $lastSort + $position + 1, $locale);
                    $parentId = $parent->id;
                }

                $children = $parents[$key]['children'] ?? [];
                foreach (array_keys($children) as $childPosition => $childKey) {
                    if (isset($systemIds[$childKey]) || (! $everything && $this->system->find($childKey) === null)) {
                        continue;
                    }
                    // A child looks like its parent unless the set says otherwise.
                    $look = [...Arr::only($parents[$key], ['color', 'group']), ...$children[$childKey]];
                    $rows[] = $this->make($childKey, $kind, $look, $parentId, $lastSort + $childPosition + 1, $locale);
                }
            }
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $look
     */
    private function make(string $key, string $kind, array $look, ?string $parentId, int $sort, string $locale): Category
    {
        $system = $this->system->find($key);
        $category = new Category([
            'parent_id' => $parentId,
            'kind' => $kind,
            'name' => (string) __($system->name ?? 'categories::defaults.'.$key, locale: $locale),
            'icon' => $system->icon ?? $look['icon'],
            'color' => $system->color ?? $look['color'],
            'budget_group' => $system === null ? ($look['group'] ?? null) : $system->budgetGroup,
            'system_key' => $system?->key,
            'default_key' => $system === null ? $key : null,
            'sort' => $sort,
            'created_by' => null,
        ]);

        return $category->forceFill([
            'id' => $category->newUniqueId(),
            'workspace_id' => $this->tree->workspace()->id,
            'created_at' => $category->freshTimestampString(),
            'updated_at' => $category->freshTimestampString(),
        ]);
    }
}
