<?php

namespace App\Modules\Contacts\Http\Controllers;

use App\Modules\Contacts\Actions\CreateDue;
use App\Modules\Contacts\Actions\DeleteDue;
use App\Modules\Contacts\Actions\UpdateDue;
use App\Modules\Contacts\Http\Requests\ListDuesRequest;
use App\Modules\Contacts\Http\Requests\SaveDueRequest;
use App\Modules\Contacts\Http\Resources\DueResource;
use App\Modules\Contacts\Models\Due;
use App\Modules\Contacts\Support\DueHolds;
use App\Modules\Contacts\Support\DueTotals;
use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Kernel\Http\Pagination\CursorPage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

final class DueController
{
    public function index(ListDuesRequest $request, ExchangeRates $rates, DueTotals $totals, DueHolds $holds): JsonResponse
    {
        Gate::authorize('viewAny', Due::class);

        $dues = $request->filter(Due::query(), $rates->today());

        return CursorPage::respond(
            (clone $dues)->withWaiting()->with(['contact', 'attachments'])->afterQuery($holds->load(...))->orderBy(...$request->order()),
            $request,
            DueResource::class,
            ['totals' => $totals->of($dues)],
        );
    }

    public function show(string $id): DueResource
    {
        $due = Due::query()->findOrFail($id);
        Gate::authorize('view', $due);

        return DueResource::one($due);
    }

    public function store(SaveDueRequest $request, CreateDue $create): JsonResponse
    {
        Gate::authorize('create', Due::class);

        return DueResource::one($create->handle($request->newDue()))->response()->setStatusCode(201);
    }

    public function update(SaveDueRequest $request, string $id, UpdateDue $update): DueResource
    {
        $due = Due::query()->findOrFail($id);
        Gate::authorize('update', $due);

        return DueResource::one($update->handle($due, $request->changes()));
    }

    public function destroy(string $id, DeleteDue $delete): Response
    {
        $due = Due::query()->findOrFail($id);
        Gate::authorize('delete', $due);
        $delete->handle($due);

        return response()->noContent();
    }
}
