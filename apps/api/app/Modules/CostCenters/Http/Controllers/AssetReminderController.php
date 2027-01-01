<?php

namespace App\Modules\CostCenters\Http\Controllers;

use App\Modules\CostCenters\Actions\CompleteAssetReminder;
use App\Modules\CostCenters\Actions\DeleteAssetReminder;
use App\Modules\CostCenters\Actions\SaveAssetReminder;
use App\Modules\CostCenters\Actions\SnoozeAssetReminder;
use App\Modules\CostCenters\Http\Requests\CompleteAssetReminderRequest;
use App\Modules\CostCenters\Http\Requests\SaveAssetLogRequest;
use App\Modules\CostCenters\Http\Requests\SaveAssetReminderRequest;
use App\Modules\CostCenters\Http\Resources\AssetReminderResource;
use App\Modules\CostCenters\Models\AssetReminder;
use App\Modules\CostCenters\Models\CostCenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

final class AssetReminderController
{
    public function index(string $id): AnonymousResourceCollection
    {
        Gate::authorize('view', $costCenter = CostCenter::query()->findOrFail($id));

        return AssetReminderResource::collection(AssetReminderResource::load(AssetReminder::query()->where('cost_center_id', $costCenter->id))->get());
    }

    public function store(SaveAssetReminderRequest $request, string $id, SaveAssetReminder $save): JsonResponse
    {
        Gate::authorize('view', $costCenter = CostCenter::query()->findOrFail($id));
        Gate::authorize('create', AssetReminder::class);

        return AssetReminderResource::one($save->handle($costCenter, $request->fields())->id)->response()->setStatusCode(201);
    }

    public function update(SaveAssetReminderRequest $request, string $id, string $reminder, SaveAssetReminder $save): AssetReminderResource
    {
        return AssetReminderResource::one($save->handle($this->reminder($id, $reminder, 'update'), $request->fields())->id);
    }

    public function destroy(string $id, string $reminder, DeleteAssetReminder $delete): Response
    {
        $delete->handle($this->reminder($id, $reminder, 'delete'));

        return response()->noContent();
    }

    public function done(CompleteAssetReminderRequest $request, string $id, string $reminder, CompleteAssetReminder $complete): AssetReminderResource
    {
        $data = $request->validated();

        return AssetReminderResource::one($complete->handle($this->reminder($id, $reminder, 'complete'), $data['done_on'] ?? null, $data['odometer'] ?? null)->id);
    }

    public function snooze(Request $request, string $id, string $reminder, SnoozeAssetReminder $snooze): AssetReminderResource
    {
        $reminder = $this->reminder($id, $reminder, 'complete');
        $data = $request->validate(['until' => ['required', ...SaveAssetLogRequest::DAY]]);

        return AssetReminderResource::one($snooze->handle($reminder, $data['until'])->id);
    }

    private function reminder(string $costCenterId, string $id, string $ability): AssetReminder
    {
        $reminder = AssetReminder::query()->where('cost_center_id', $costCenterId)->findOrFail($id);
        Gate::authorize($ability, $reminder);

        return $reminder;
    }
}
