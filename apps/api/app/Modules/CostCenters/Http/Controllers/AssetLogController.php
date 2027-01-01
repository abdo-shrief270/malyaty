<?php

namespace App\Modules\CostCenters\Http\Controllers;

use App\Modules\CostCenters\Actions\DeleteAssetLog;
use App\Modules\CostCenters\Actions\RecordAssetLog;
use App\Modules\CostCenters\Actions\UpdateAssetLog;
use App\Modules\CostCenters\Http\Requests\SaveAssetLogRequest;
use App\Modules\CostCenters\Http\Resources\AssetLogResource;
use App\Modules\CostCenters\Models\AssetLog;
use App\Modules\CostCenters\Models\CostCenter;
use App\Modules\Kernel\Http\Pagination\CursorPage;
use App\Modules\Transactions\Models\Transaction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

final class AssetLogController
{
    public function index(Request $request, string $id): JsonResponse
    {
        Gate::authorize('view', $costCenter = CostCenter::query()->findOrFail($id));

        return CursorPage::respond(AssetLog::query()->where('cost_center_id', $costCenter->id)->withExpense()->orderByDesc('logged_on'), $request, AssetLogResource::class);
    }

    public function store(SaveAssetLogRequest $request, string $id, RecordAssetLog $record): JsonResponse
    {
        Gate::authorize('view', $costCenter = CostCenter::query()->findOrFail($id));
        Gate::authorize('create', AssetLog::class);
        $data = $request->fields();
        if (isset($data['amount'])) {
            Gate::authorize('create', Transaction::class);
        }
        if (isset($data['transaction_id'])) {
            Gate::authorize('viewAny', Transaction::class);
        }

        return AssetLogResource::one($record->handle($costCenter, $data)->id)->response()->setStatusCode(201);
    }

    public function update(SaveAssetLogRequest $request, string $id, string $log, UpdateAssetLog $update): AssetLogResource
    {
        return AssetLogResource::one($update->handle($this->log($id, $log, 'update'), $request->fields())->id);
    }

    public function destroy(Request $request, string $id, string $log, DeleteAssetLog $delete): Response
    {
        $log = $this->log($id, $log, 'delete');
        $request->validate(['cancel_transaction' => ['sometimes', 'nullable', Rule::in(['true', 'false', '1', '0'])]]);
        $delete->handle($log, $request->boolean('cancel_transaction'));

        return response()->noContent();
    }

    private function log(string $costCenterId, string $id, string $ability): AssetLog
    {
        $log = AssetLog::query()->where('cost_center_id', $costCenterId)->findOrFail($id);
        Gate::authorize($ability, $log);

        return $log;
    }
}
