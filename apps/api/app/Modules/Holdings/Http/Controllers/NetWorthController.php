<?php

namespace App\Modules\Holdings\Http\Controllers;

use App\Modules\Holdings\Http\Requests\NetWorthHistoryRequest;
use App\Modules\Holdings\Http\Resources\HoldingResource;
use App\Modules\Holdings\Models\Holding;
use App\Modules\Holdings\Support\NetWorth;
use App\Modules\Holdings\Support\OwedLine;
use App\Modules\Holdings\Support\OwnedLine;
use App\Modules\Holdings\Support\Position;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

final class NetWorthController
{
    public function __construct(private readonly NetWorth $netWorth, private readonly WorkspaceContext $context) {}

    public function show(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Holding::class);
        $positions = $this->netWorth->yearAgoAndToday();
        /** @var Position $today */
        $today = array_last($positions);
        $single = HoldingResource::load(Holding::query())->findMany(array_filter(array_map(fn (OwnedLine $line): ?string => $line->holding?->id, $today->owns)));
        $cardDays = $this->netWorth->cardDays();
        $holdings = collect(HoldingResource::collection($single)->resolve($request))->keyBy('id');

        return new JsonResponse(['data' => [
            ...$today->point(),
            'change' => $this->netWorth->change($positions),
            'owns' => array_map(fn (OwnedLine $line): array => [
                'kind' => $line->kind, 'count' => $line->count, 'amount' => $line->amount, 'holding' => $line->holding === null ? null : $holdings[$line->holding->id],
            ], $today->owns),
            'owes' => array_map(fn (OwedLine $line): array => [...$line->toArray(), 'due_on' => $line->dueOn ?? $cardDays[(string) $line->id] ?? null], $today->owes),
            'missing_currencies' => $today->missing,
            'without_price' => array_map(fn (string $id, string $name): array => ['id' => $id, 'name' => $name], array_keys($today->withoutPrice), $today->withoutPrice),
            'leaves_out' => $this->netWorth->leavesOut(),
        ]]);
    }

    public function history(NetWorthHistoryRequest $request): JsonResponse
    {
        Gate::authorize('viewAny', Holding::class);
        $positions = $this->netWorth->months($request->months());

        return new JsonResponse([
            'data' => array_map(fn (Position $position): array => $position->point(), $positions),
            'meta' => ['currency' => $this->context->requireWorkspace()->baseCurrency(), 'missing_currencies' => NetWorth::missing($positions)],
        ]);
    }
}
