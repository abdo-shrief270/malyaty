<?php

namespace App\Modules\Calendar\Http\Controllers;

use App\Modules\Calendar\Actions\CreateFeed;
use App\Modules\Calendar\Actions\DeleteFeed;
use App\Modules\Calendar\Actions\UpdateFeed;
use App\Modules\Calendar\Http\Requests\SaveFeedRequest;
use App\Modules\Calendar\Http\Resources\CalendarFeedResource;
use App\Modules\Calendar\Models\CalendarFeed;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

final class FeedController
{
    public function __construct(private readonly WorkspaceContext $context) {}

    public function index(): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', CalendarFeed::class);

        return CalendarFeedResource::collection(CalendarFeed::query()->visibleTo((string) $this->context->userId())->orderByDesc('id')->get());
    }

    public function store(SaveFeedRequest $request, CreateFeed $create): JsonResponse
    {
        Gate::authorize('create', CalendarFeed::class);
        ['feed' => $feed, 'token' => $token] = $create->handle($request->fields());

        return (new CalendarFeedResource($feed))->additional(['meta' => ['url' => url('/api/v1/ics/'.$token)]])->response()->setStatusCode(201);
    }

    public function show(string $id): CalendarFeedResource
    {
        $feed = $this->feed($id);
        Gate::authorize('view', $feed);

        return new CalendarFeedResource($feed);
    }

    public function update(SaveFeedRequest $request, string $id, UpdateFeed $update): CalendarFeedResource
    {
        $feed = $this->feed($id);
        Gate::authorize('update', $feed);

        return new CalendarFeedResource($update->handle($feed, $request->fields()));
    }

    public function destroy(string $id, DeleteFeed $delete): Response
    {
        $feed = $this->feed($id);
        Gate::authorize('delete', $feed);
        $delete->handle($feed);

        return response()->noContent();
    }

    /** Somebody else's is not there: 404, as for an id that does not exist. */
    private function feed(string $id): CalendarFeed
    {
        return CalendarFeed::query()->visibleTo((string) $this->context->userId())->findOrFail($id);
    }
}
