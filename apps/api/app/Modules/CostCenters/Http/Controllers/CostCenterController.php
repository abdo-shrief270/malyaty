<?php

namespace App\Modules\CostCenters\Http\Controllers;

use App\Modules\CostCenters\Actions\DeleteCostCenter;
use App\Modules\CostCenters\Actions\SaveCostCenter;
use App\Modules\CostCenters\Http\Requests\ListCostCentersRequest;
use App\Modules\CostCenters\Http\Requests\SaveCostCenterRequest;
use App\Modules\CostCenters\Http\Resources\CostCenterResource;
use App\Modules\CostCenters\Models\CostCenter;
use App\Modules\Kernel\Http\Pagination\CursorPage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

final class CostCenterController
{
    public function index(ListCostCentersRequest $request): JsonResponse
    {
        Gate::authorize('viewAny', CostCenter::class);

        return CursorPage::respond($request->costCenters()->withOdometer(), $request, CostCenterResource::class);
    }

    public function show(string $id): CostCenterResource
    {
        return CostCenterResource::one($this->costCenter($id, 'view')->id);
    }

    public function store(SaveCostCenterRequest $request, SaveCostCenter $save): JsonResponse
    {
        Gate::authorize('create', CostCenter::class);

        return CostCenterResource::one($save->handle(null, $request->validated())->id)->response()->setStatusCode(201);
    }

    public function update(SaveCostCenterRequest $request, string $id, SaveCostCenter $save): CostCenterResource
    {
        return CostCenterResource::one($save->handle($this->costCenter($id, 'update'), $request->validated())->id);
    }

    public function destroy(string $id, DeleteCostCenter $delete): Response
    {
        $delete->handle($this->costCenter($id, 'delete'));

        return response()->noContent();
    }

    private function costCenter(string $id, string $ability): CostCenter
    {
        $costCenter = CostCenter::query()->findOrFail($id);
        Gate::authorize($ability, $costCenter);

        return $costCenter;
    }
}
