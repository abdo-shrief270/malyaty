<?php

namespace App\Modules\TimeTracking\Http\Controllers;

use App\Modules\Kernel\Http\Pagination\CursorPage;
use App\Modules\Projects\Support\BillableWork;
use App\Modules\TimeTracking\Actions\DeleteTimeEntry;
use App\Modules\TimeTracking\Actions\SaveTimeEntry;
use App\Modules\TimeTracking\Http\Requests\ListTimeEntriesRequest;
use App\Modules\TimeTracking\Http\Requests\SaveTimeEntryRequest;
use App\Modules\TimeTracking\Http\Resources\TimeEntryResource;
use App\Modules\TimeTracking\Models\TimeEntry;
use App\Modules\TimeTracking\Support\TimeTotals;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

final class TimeEntryController
{
    public function index(ListTimeEntriesRequest $request, BillableWork $work, TimeTotals $totals): JsonResponse
    {
        Gate::authorize('viewAny', TimeEntry::class);
        $entries = $request->entries($work);

        return CursorPage::respond(
            tap((clone $entries)->orderBy('worked_on', 'desc'), TimeEntryResource::load(...)),
            $request,
            TimeEntryResource::class,
            ['totals' => $totals->of($entries)],
        );
    }

    public function show(string $id): TimeEntryResource
    {
        $entry = TimeEntry::query()->findOrFail($id);
        Gate::authorize('view', $entry);

        return TimeEntryResource::one($entry);
    }

    public function store(SaveTimeEntryRequest $request, SaveTimeEntry $save): JsonResponse
    {
        Gate::authorize('create', TimeEntry::class);

        return TimeEntryResource::one($save->handle(null, $request->fields()))->response()->setStatusCode(201);
    }

    public function update(SaveTimeEntryRequest $request, string $id, SaveTimeEntry $save): TimeEntryResource
    {
        $entry = TimeEntry::query()->findOrFail($id);
        Gate::authorize('update', $entry);

        return TimeEntryResource::one($save->handle($entry, $request->fields()));
    }

    public function destroy(string $id, DeleteTimeEntry $delete): Response
    {
        $entry = TimeEntry::query()->findOrFail($id);
        Gate::authorize('delete', $entry);
        $delete->handle($entry);

        return response()->noContent();
    }
}
