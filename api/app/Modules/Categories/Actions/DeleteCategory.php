<?php

namespace App\Modules\Categories\Actions;

use App\Modules\Categories\Models\Category;
use App\Modules\Categories\Support\CategoryTree;
use App\Modules\Categories\Support\CategoryUsage;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Http\Errors\ApiException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/** Deletes a category that nothing uses. One in use is archived instead. */
final class DeleteCategory
{
    private const string FOREIGN_KEY_VIOLATION = '23503';

    public function __construct(
        private readonly CategoryTree $tree,
        private readonly CategoryUsage $usage,
        private readonly ActivityLogger $activity,
    ) {}

    public function handle(Category $category): void
    {
        $this->tree->change(function () use ($category): void {
            // Waits for entries that are being recorded in it right now, and keeps new ones out.
            $category = Category::query()->lockForUpdate()->findOrFail($category->id);
            if ($category->isSystem()) {
                throw ApiException::unprocessable('system_category_is_fixed', __('categories::errors.system_category_is_fixed'));
            }
            if ($category->children()->exists()) {
                throw ApiException::conflict('category_has_children', __('categories::errors.category_has_children'));
            }
            if ($this->usage->isUsed($category)) {
                throw self::inUse();
            }

            $this->activity->record('category.deleted', $category, ['name' => $category->name, 'kind' => $category->kind]);
            try {
                DB::transaction(fn () => $category->delete());
            } catch (QueryException $e) {
                // A table of a module that registered no check still points at it.
                throw (string) $e->getCode() === self::FOREIGN_KEY_VIOLATION ? self::inUse() : $e;
            }
        });
    }

    private static function inUse(): ApiException
    {
        return ApiException::conflict('category_in_use', __('categories::errors.category_in_use'));
    }
}
