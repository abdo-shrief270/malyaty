<?php

namespace App\Modules\Departments\Support;

use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Two changes of the departments of a workspace take turns, and each decides on what the one before it left behind: a department
 * could become a part while it gets a part itself. As CategoryTree of Categories does it.
 */
final class DepartmentTree
{
    public function __construct(private readonly WorkspaceContext $context) {}

    /**
     * @template T
     *
     * @param  Closure(): T  $change
     * @return T
     */
    public function change(Closure $change): mixed
    {
        return DB::transaction(function () use ($change): mixed {
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['departments:'.$this->context->requireId('Changing departments')]);

            return $change();
        });
    }
}
