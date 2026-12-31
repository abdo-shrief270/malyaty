<?php

namespace App\Modules\Budgets\Support;

use App\Modules\Categories\Models\Category;
use Illuminate\Database\Eloquent\Collection;

/**
 * The categories of expenses, as they are now, in the order people gave them. A category that moved to another parent counts there in
 * every month.
 *
 * @phpstan-type CategoryData array{id: string, name: string, icon: string|null, color: string|null, is_archived: bool, parent_id: string|null}
 */
final readonly class ExpenseCategories
{
    /**
     * @param  Collection<array-key, Category>  $all  by id
     */
    private function __construct(public Collection $all) {}

    public static function read(): self
    {
        return new self(Category::query()->inTreeOrder()->where('categories.kind', Category::EXPENSE)->get()->keyBy('id'));
    }

    /**
     * It and its sub-categories.
     *
     * @return list<string>
     */
    public function under(string $id): array
    {
        return [$id, ...array_map(strval(...), array_values($this->all->where('parent_id', $id)->modelKeys()))];
    }

    public function parentOf(string $id): ?string
    {
        return $this->all->get($id)?->parent_id;
    }

    /** Its own group, or that of its parent. */
    public function groupOf(string $id): ?string
    {
        $category = $this->all->get($id);

        return $category === null ? null : $category->budget_group ?? $this->all->get((string) $category->parent_id)?->budget_group;
    }

    /** Where it stands in the order. */
    public function position(string $id): int
    {
        $position = array_search($id, $this->all->keys()->all(), true);

        return $position === false ? PHP_INT_MAX : (int) $position;
    }

    /**
     * @return CategoryData|null null for '', which stands for no category
     */
    public function data(string $id): ?array
    {
        $category = $this->all->get($id);

        return $category === null ? null : self::describe($category);
    }

    /**
     * `BudgetCategory` in the contract.
     *
     * @return CategoryData
     */
    public static function describe(Category $category): array
    {
        return [
            'id' => $category->id, 'name' => $category->name, 'icon' => $category->icon, 'color' => $category->color,
            'is_archived' => $category->is_archived, 'parent_id' => $category->parent_id,
        ];
    }
}
