<?php

namespace App\Modules\Categories\Policies;

use App\Modules\Categories\Models\Category;
use App\Modules\Kernel\Policies\ModulePolicy;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Categories are one shared list. A member who may "create and edit own entries" (docs/01-architecture.md §3) adds
 * categories and changes the ones they made; everybody else's and the default ones need `categories.manage`.
 */
final class CategoryPolicy extends ModulePolicy
{
    protected function module(): string
    {
        return 'categories';
    }

    /** Archiving a parent archives its children, so it needs the right to change each of them. */
    public function archive(Authenticatable $user, Category $category): bool
    {
        return $this->update($user, $category)
            && ($this->may('manage') || ! $category->children()->where('is_archived', false)
                ->where(fn ($query) => $query->whereNull('created_by')->orWhere('created_by', '<>', $user->getAuthIdentifier()))->exists());
    }

    /** A new order moves everybody's categories. */
    public function reorder(Authenticatable $user): bool
    {
        return $this->may('update') && $this->may('manage');
    }
}
