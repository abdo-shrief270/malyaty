<?php

namespace App\Modules\Scheduled\Http\Controllers;

use App\Modules\Kernel\Http\Pagination\CursorPage;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Scheduled\Actions\CreateScheduledItem;
use App\Modules\Scheduled\Actions\DeleteScheduledItem;
use App\Modules\Scheduled\Actions\PauseScheduledItem;
use App\Modules\Scheduled\Actions\ResumeScheduledItem;
use App\Modules\Scheduled\Actions\UpdateScheduledItem;
use App\Modules\Scheduled\Http\Requests\ListScheduledItemsRequest;
use App\Modules\Scheduled\Http\Requests\PreviewScheduleRequest;
use App\Modules\Scheduled\Http\Requests\SaveScheduledItemRequest;
use App\Modules\Scheduled\Http\Resources\ScheduledItemResource;
use App\Modules\Scheduled\Models\ScheduledItem;
use App\Modules\Scheduled\Support\ItemInput;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

final class ScheduledItemController
{
    /** What the form shows below the dates. */
    private const int DAYS_IN_PREVIEW = 6;

    public function __construct(private readonly WorkspaceContext $context) {}

    public function index(ListScheduledItemsRequest $request): JsonResponse
    {
        Gate::authorize('viewAny', ScheduledItem::class);
        $items = $request->filter(ScheduledItem::query()->visibleTo((string) $this->context->userId()));

        return CursorPage::respond(ScheduledItemResource::load($items)->orderBy('next_sort'), $request, ScheduledItemResource::class);
    }

    public function show(string $id): ScheduledItemResource
    {
        return ScheduledItemResource::one($this->item($id, 'view'));
    }

    public function store(SaveScheduledItemRequest $request, CreateScheduledItem $create): JsonResponse
    {
        Gate::authorize('create', ScheduledItem::class);

        return ScheduledItemResource::one($create->handle($request->newItem()))->response()->setStatusCode(201);
    }

    public function preview(PreviewScheduleRequest $request, ItemInput $input): JsonResponse
    {
        Gate::authorize('create', ScheduledItem::class);
        $schedule = $request->schedule();
        // An item that began long ago sends its first day, and sees what comes now.
        $input->ensureFits($schedule, isNew: false);
        $days = [];
        for ($day = $schedule->next($input->yesterday()); $day !== null && count($days) < self::DAYS_IN_PREVIEW; $day = $schedule->next($day)) {
            $days[] = $day;
        }

        return response()->json(['data' => ['days' => $days, 'count' => $schedule->count(), 'last_on' => $schedule->last()]]);
    }

    public function update(SaveScheduledItemRequest $request, string $id, UpdateScheduledItem $update): ScheduledItemResource
    {
        return ScheduledItemResource::one($update->handle($this->item($id, 'update'), $request->fields()));
    }

    public function destroy(string $id, DeleteScheduledItem $delete): Response
    {
        $item = $this->item($id, 'delete');
        // It cancels what waits to be confirmed, and that takes the right to those.
        foreach ($delete->waiting($item) as $transaction) {
            Gate::authorize('delete', $transaction);
        }
        $delete->handle($item);

        return response()->noContent();
    }

    public function pause(string $id, PauseScheduledItem $pause): ScheduledItemResource
    {
        return ScheduledItemResource::one($pause->handle($this->item($id, 'update')));
    }

    public function resume(string $id, ResumeScheduledItem $resume): ScheduledItemResource
    {
        return ScheduledItemResource::one($resume->handle($this->item($id, 'update')));
    }

    private function item(string $id, string $ability): ScheduledItem
    {
        $item = ScheduledItem::query()->visibleTo((string) $this->context->userId())->findOrFail($id);
        Gate::authorize($ability, $item);

        return $item;
    }
}
