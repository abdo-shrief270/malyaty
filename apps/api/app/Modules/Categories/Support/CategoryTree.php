<?php

namespace App\Modules\Categories\Support;

use App\Modules\Categories\Models\Category;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Tenancy\Models\Workspace;
use Closure;
use Illuminate\Support\Facades\DB;

/** What the Actions that change the tree of categories share. */
final class CategoryTree
{
    public function __construct(private readonly WorkspaceContext $context, private readonly SystemCategories $system) {}

    /**
     * Two changes at once in a workspace take turns, and each decides on what the one before it left behind: a
     * category could become a child while it is given a child, or two orders could mix. An advisory lock and not the
     * workspace's row, because every insert that points at the workspace waits for that row.
     *
     * @template T
     *
     * @param  Closure(): T  $change
     * @return T
     */
    public function change(Closure $change): mixed
    {
        return DB::transaction(function () use ($change): mixed {
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['categories:'.$this->context->requireId('Changing categories')]);

            return $change();
        });
    }

    /** The position after the last category of a group. */
    public function nextSort(?string $parentId, string $kind): int
    {
        return (int) Category::query()->inGroup($parentId, $kind)->max('sort') + 1;
    }

    /**
     * The category a client chose as the parent, if it can be one for a category of this kind.
     *
     * @param  string|null  $kind  null takes the kind of the parent
     */
    public function parent(string $id, ?string $kind): Category
    {
        $parent = Category::query()->find($id) ?? throw self::invalid('parent_id', 'parent_unknown');
        $problem = match (true) {
            $parent->parent_id !== null => 'parent_is_child',
            $parent->is_archived => 'parent_is_archived',
            // What is inside it would look like money that does not count, and count.
            ! $this->system->counts($parent) => 'parent_is_not_counted',
            $kind !== null && $parent->kind !== $kind => 'parent_of_other_kind',
            default => null,
        };

        return $problem === null ? $parent : throw self::invalid('parent_id', $problem);
    }

    /**
     * `422 validation_failed` on a field, with a message of this module.
     *
     * @param  array<string, int|string>  $replace
     */
    public static function invalid(string $field, string $message, array $replace = []): ApiException
    {
        return ApiException::unprocessable('validation_failed', details: ['fields' => [$field => [__('categories::errors.'.$message, $replace)]]]);
    }

    /** The bound workspace with its language, which the Kernel's Workspace does not tell. */
    public function workspace(): Workspace
    {
        $bound = $this->context->workspace();

        return $bound instanceof Workspace ? $bound : Workspace::withTrashed()->findOrFail($this->context->requireId('Reading the workspace'));
    }
}
