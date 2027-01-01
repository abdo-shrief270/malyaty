<?php

namespace App\Modules\Departments\Http\Controllers;

use App\Modules\Departments\Actions\DeleteDepartment;
use App\Modules\Departments\Actions\SaveDepartment;
use App\Modules\Departments\Http\Requests\DepartmentsSummaryRequest;
use App\Modules\Departments\Http\Requests\ListDepartmentsRequest;
use App\Modules\Departments\Http\Requests\SaveDepartmentRequest;
use App\Modules\Departments\Http\Resources\DepartmentResource;
use App\Modules\Departments\Models\Department;
use App\Modules\Departments\Support\DepartmentSpending;
use App\Modules\Transactions\Models\Transaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

final class DepartmentController
{
    public function index(ListDepartmentsRequest $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', Department::class);
        $isArchived = $request->isArchived();

        return DepartmentResource::collection(Department::query()->inTreeOrder()->withActivePartsOfOthers((string) $request->user()?->getAuthIdentifier())
            ->when($isArchived !== null, fn (Builder $departments) => $departments->where('is_archived', $isArchived))->get());
    }

    public function store(SaveDepartmentRequest $request, SaveDepartment $save): JsonResponse
    {
        Gate::authorize('create', Department::class);

        return (new DepartmentResource($save->handle(null, $request->fields())->refresh()))->response()->setStatusCode(201);
    }

    public function update(SaveDepartmentRequest $request, string $id, SaveDepartment $save): DepartmentResource
    {
        return new DepartmentResource($save->handle($this->department($id, 'update'), $request->fields()));
    }

    public function destroy(string $id, DeleteDepartment $delete): Response
    {
        $delete->handle($this->department($id, 'delete'));

        return response()->noContent();
    }

    public function summary(DepartmentsSummaryRequest $request, DepartmentSpending $spending): JsonResponse
    {
        Gate::authorize('viewAny', Department::class);
        Gate::authorize('viewAny', Transaction::class);
        $period = $request->period();
        $spent = $spending->in($period);

        return response()->json(['data' => [
            'period' => $period->toArray(),
            ...$spent,
            'departments' => array_map(fn (array $entry): array => [...$entry, 'department' => new DepartmentResource($entry['department'])], $spent['departments']),
        ]]);
    }

    private function department(string $id, string $ability): Department
    {
        $department = Department::query()->findOrFail($id);
        Gate::authorize($ability, $department);

        return $department;
    }
}
