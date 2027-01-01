<?php

namespace App\Modules\Departments\Actions;

use App\Modules\Departments\Models\Department;
use App\Modules\Departments\Support\DepartmentTree;
use App\Modules\Departments\Support\Refused;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Transactions\Models\TransactionLine;

/** Deletes a department that nothing points at. One with a history is archived instead. */
final class DeleteDepartment
{
    public function __construct(private readonly DepartmentTree $tree, private readonly ActivityLogger $activity) {}

    public function handle(Department $department): void
    {
        $this->tree->change(function () use ($department): void {
            // Waits for what is being recorded for it right now, and keeps new rows out (EntryDepartments).
            $department = Department::query()->lockForUpdate()->findOrFail($department->id);
            if (Department::query()->where('parent_id', $department->id)->exists()) {
                throw Refused::conflict('department_has_children');
            }
            // Every line counts, also a private one: the answer says only that there is something.
            if (TransactionLine::query()->where('department_id', $department->id)->exists()) {
                throw Refused::conflict('department_in_use');
            }

            $this->activity->record('department.deleted', $department, $department->only(['name', 'parent_id']));
            $department->delete();
        });
    }
}
