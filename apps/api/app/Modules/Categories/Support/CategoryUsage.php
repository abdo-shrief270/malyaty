<?php

namespace App\Modules\Categories\Support;

use App\Modules\Categories\Models\Category;
use Closure;

/**
 * Who uses a category. A category in use cannot be deleted or change its kind, and this module does not know the
 * tables of the others, so a module that stores a `category_id` registers a check in its service provider:
 *
 *     $this->app->make(CategoryUsage::class)->register('transactions',
 *         fn (string $categoryId): bool => TransactionLine::query()->where('category_id', $categoryId)->exists());
 *
 * The check runs with the workspace bound, inside the transaction that holds the category's row, and counts every
 * row, also the private and the deleted ones that could come back: the answer to the client says only that the
 * category is in use. So that nothing slips in between the check and the delete, the column also has a foreign key to
 * `categories` (which a delete respects by itself), see README.md.
 */
final class CategoryUsage
{
    /** @var array<string, Closure(string): bool> */
    private array $checks = [];

    /**
     * @param  string  $module  the key of the module that asks; registering again replaces its check
     * @param  Closure(string): bool  $isUsed  gets the category's id
     */
    public function register(string $module, Closure $isUsed): void
    {
        $this->checks[$module] = $isUsed;
    }

    public function isUsed(Category $category): bool
    {
        foreach ($this->checks as $isUsed) {
            if ($isUsed($category->id)) {
                return true;
            }
        }

        return false;
    }
}
