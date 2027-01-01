<?php

namespace App\Modules\Departments;

use App\Modules\Departments\Models\Department;
use App\Modules\Departments\Support\EntryDepartments;
use App\Modules\Reports\Support\ReportGroup;
use App\Modules\Reports\Support\ReportGroups;
use App\Modules\Transactions\Support\Dimensions;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\ServiceProvider;

final class DepartmentsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // The `subject_type` in the activity log.
        Relation::morphMap(['department' => Department::class]);

        $this->app->make(Dimensions::class)->register('department_id', fn (array $ids, array $current) => $this->app->make(EntryDepartments::class)->many($ids));
        $this->app->make(ReportGroups::class)->register(new ReportGroup(
            'department', 'departments::reports.group', 'departments::reports.none', 'transaction_lines.department_id',
            fn (array $ids): array => Department::query()->whereKey($ids)->pluck('name', 'id')->all(),
            ['departments.view', 'transactions.view'], 'departments',
        ));
    }
}
