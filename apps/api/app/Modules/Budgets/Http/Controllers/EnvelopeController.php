<?php

namespace App\Modules\Budgets\Http\Controllers;

use App\Modules\Budgets\Actions\SaveEnvelopes;
use App\Modules\Budgets\Http\Requests\MonthRequest;
use App\Modules\Budgets\Http\Requests\SaveEnvelopesRequest;
use App\Modules\Budgets\Support\MonthStatus;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Http\JsonResponse;

final class EnvelopeController
{
    public function __construct(private readonly WorkspaceContext $context, private readonly MonthStatus $status) {}

    public function show(MonthRequest $request): JsonResponse
    {
        $this->context->authorize('budgets.view');

        return new JsonResponse(['data' => $this->status->envelopes($request->month())]);
    }

    public function update(SaveEnvelopesRequest $request, SaveEnvelopes $save): JsonResponse
    {
        $this->context->authorize('budgets.update');
        $save->handle($request->month(), $request->envelopes());

        return new JsonResponse(['data' => $this->status->envelopes($request->month())]);
    }
}
