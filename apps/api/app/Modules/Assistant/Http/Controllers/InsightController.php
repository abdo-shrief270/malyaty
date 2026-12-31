<?php

namespace App\Modules\Assistant\Http\Controllers;

use App\Modules\Assistant\Actions\AskInsight;
use App\Modules\Assistant\Http\Requests\InsightRequest;
use App\Modules\Assistant\Http\Resources\InsightResource;
use App\Modules\Assistant\Models\Insight;
use App\Modules\Auth\Models\User;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Http\JsonResponse;

/** What Claude wrote about a month for this member. */
final class InsightController
{
    public function __construct(private readonly WorkspaceContext $context) {}

    public function show(InsightRequest $request): JsonResponse
    {
        $this->context->authorize('assistant.view');

        return $this->answer($request->month());
    }

    public function store(InsightRequest $request, AskInsight $ask): JsonResponse
    {
        $this->context->authorize('assistant.view');
        /** @var User $user */
        $user = $request->user();
        $ask->handle($user, $request->month());

        return $this->answer($request->month());
    }

    private function answer(string $month): JsonResponse
    {
        return new JsonResponse(['data' => InsightResource::of($month, Insight::query()->of((string) $this->context->userId())->where('month', $month)->first())]);
    }
}
