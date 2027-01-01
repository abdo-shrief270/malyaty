<?php

namespace App\Modules\Departments\Actions;

use App\Modules\Departments\Models\Department;
use App\Modules\Departments\Support\DepartmentTree;
use App\Modules\Departments\Support\Refused;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Support\Facades\Gate;

/**
 * Adds a department or changes one: its name, what it is a part of, or whether it is archived. Archiving one archives its parts
 * too, so the acting member has to be one who may change each of them; bringing it back brings back only itself. What was
 * recorded for it stays as it is.
 */
final class SaveDepartment
{
    public function __construct(private readonly DepartmentTree $tree, private readonly WorkspaceContext $context, private readonly ActivityLogger $activity) {}

    /**
     * @param  Department|null  $department  null for a new one, which needs a `name`
     * @param  array{name?: string, parent_id?: string|null, is_archived?: bool}  $data  only what changes
     */
    public function handle(?Department $department, array $data): Department
    {
        return $this->tree->change(function () use ($department, $data): Department {
            if ($department === null && Department::query()->count() >= Department::MAX_PER_WORKSPACE) {
                throw Refused::conflict('department_limit_reached', ['limit' => Department::MAX_PER_WORKSPACE]);
            }

            $department = $department === null ? new Department(['created_by' => $this->context->userId()]) : Department::query()->lock('for no key update')->findOrFail($department->id);
            $department->fill($data);
            if ($department->parent_id !== null && $department->isDirty('parent_id')) {
                self::ensureCanGoInto($department, $department->parent_id);
            } elseif ($department->parent_id !== null && $department->isDirty('is_archived') && ! $department->is_archived
                && Department::query()->whereKey($department->parent_id)->where('is_archived', true)->exists()) {
                throw Refused::conflict('department_parent_archived');
            }

            $isNew = ! $department->exists;
            if (! $isNew && $department->isDirty('is_archived') && $department->is_archived) {
                // Here and not before: another part could have come meanwhile.
                Gate::authorize('archive', $department);
            }
            $changes = ActivityLogger::changes($department);
            if (! $isNew && $changes === []) {
                return $department;
            }
            $department->save();
            if (isset($changes['is_archived']) && $department->is_archived) {
                $parts = Department::query()->where('parent_id', $department->id)->where('is_archived', false);
                $changes['children_archived'] = $parts->pluck('id')->all();
                $parts->update(['is_archived' => true]);
            }
            $this->activity->record($isNew ? 'department.created' : 'department.updated', $department, $isNew ? $department->only(['name', 'parent_id']) : $changes);

            return $department;
        });
    }

    private static function ensureCanGoInto(Department $department, string $parentId): void
    {
        $parent = Department::query()->find($parentId);
        $problem = match (true) {
            $parent === null => 'parent_unknown',
            $parentId === $department->id => 'parent_is_self',
            $parent->parent_id !== null => 'parent_is_part',
            $parent->is_archived => 'parent_is_archived',
            $department->exists && Department::query()->where('parent_id', $department->id)->exists() => 'has_parts',
            default => null,
        };
        if ($problem !== null) {
            throw Refused::field('parent_id', $problem);
        }
    }
}
