<?php

namespace App\Modules\Scheduled\Http\Controllers;

use App\Modules\Kernel\Http\Pagination\CursorPage;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Scheduled\Actions\ConfirmOccurrence;
use App\Modules\Scheduled\Actions\ReopenOccurrence;
use App\Modules\Scheduled\Actions\SkipOccurrence;
use App\Modules\Scheduled\Http\Requests\ConfirmOccurrenceRequest;
use App\Modules\Scheduled\Http\Requests\ListScheduledOccurrencesRequest;
use App\Modules\Scheduled\Http\Resources\ScheduledOccurrenceResource;
use App\Modules\Scheduled\Models\ScheduledItem;
use App\Modules\Scheduled\Models\ScheduledOccurrence;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

final class ScheduledOccurrenceController
{
    public function __construct(private readonly WorkspaceContext $context) {}

    public function index(ListScheduledOccurrencesRequest $request): JsonResponse
    {
        Gate::authorize('viewAny', ScheduledItem::class);
        $occurrences = $request->filter(ScheduledOccurrence::query()->visibleTo((string) $this->context->userId()));

        return CursorPage::respond($occurrences->with(ScheduledOccurrenceResource::RELATIONS), $request, ScheduledOccurrenceResource::class);
    }

    public function confirm(ConfirmOccurrenceRequest $request, string $id, ConfirmOccurrence $confirm): ScheduledOccurrenceResource
    {
        return $this->answer($confirm->handle($this->occurrence($id, 'confirm'), $request->fields()));
    }

    public function skip(string $id, SkipOccurrence $skip): ScheduledOccurrenceResource
    {
        return $this->answer($skip->handle($this->occurrence($id, 'skip')));
    }

    public function reopen(string $id, ReopenOccurrence $reopen): ScheduledOccurrenceResource
    {
        return $this->answer($reopen->handle($this->occurrence($id, 'reopen')));
    }

    private function occurrence(string $id, string $ability): ScheduledOccurrence
    {
        $occurrence = ScheduledOccurrence::query()->visibleTo((string) $this->context->userId())->with(ScheduledOccurrenceResource::RELATIONS)->findOrFail($id);
        Gate::authorize($ability, $occurrence);

        return $occurrence;
    }

    private function answer(ScheduledOccurrence $occurrence): ScheduledOccurrenceResource
    {
        return new ScheduledOccurrenceResource($occurrence->load(ScheduledOccurrenceResource::RELATIONS));
    }
}
