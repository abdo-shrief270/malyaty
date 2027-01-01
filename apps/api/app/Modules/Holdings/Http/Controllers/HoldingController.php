<?php

namespace App\Modules\Holdings\Http\Controllers;

use App\Modules\Holdings\Actions\CreateHolding;
use App\Modules\Holdings\Actions\DeleteHolding;
use App\Modules\Holdings\Actions\UpdateHolding;
use App\Modules\Holdings\Actions\ValueHolding;
use App\Modules\Holdings\Http\Requests\ListHoldingsRequest;
use App\Modules\Holdings\Http\Requests\SaveHoldingRequest;
use App\Modules\Holdings\Http\Requests\ValueHoldingRequest;
use App\Modules\Holdings\Http\Resources\HoldingResource;
use App\Modules\Holdings\Http\Resources\HoldingValuationResource;
use App\Modules\Holdings\Models\Holding;
use App\Modules\Holdings\Models\HoldingValuation;
use App\Modules\Kernel\Http\Pagination\CursorPage;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

final class HoldingController
{
    public function __construct(private readonly WorkspaceContext $context) {}

    public function index(ListHoldingsRequest $request): JsonResponse
    {
        Gate::authorize('viewAny', Holding::class);

        return CursorPage::respond(HoldingResource::load($request->holdings($this->context))->orderBy('name'), $request, HoldingResource::class);
    }

    public function show(string $id): HoldingResource
    {
        return HoldingResource::one($this->holding($id, 'view')->id);
    }

    public function store(SaveHoldingRequest $request, CreateHolding $create): JsonResponse
    {
        Gate::authorize('create', Holding::class);

        return HoldingResource::one($create->handle($request->fields())->id)->response()->setStatusCode(201);
    }

    public function update(SaveHoldingRequest $request, string $id, UpdateHolding $update): HoldingResource
    {
        $holding = $this->holding($id, 'update');
        $fields = $request->fields();
        if (isset($fields['visibility']) && $fields['visibility'] !== $holding->visibility) {
            Gate::authorize('changeVisibility', $holding);
        }

        return HoldingResource::one($update->handle($holding, $fields)->id);
    }

    public function destroy(string $id, DeleteHolding $delete): Response
    {
        $delete->handle($this->holding($id, 'delete'));

        return response()->noContent();
    }

    public function valuations(Request $request, string $id): JsonResponse
    {
        $holding = $this->holding($id, 'view');

        return CursorPage::respond(
            HoldingValuation::query()->where('holding_id', $holding->id)->select('*')->selectRaw('? as holding_currency', [$holding->currency])->orderByDesc('valued_on'),
            $request,
            HoldingValuationResource::class,
        );
    }

    public function value(ValueHoldingRequest $request, string $id, ValueHolding $value): JsonResponse
    {
        $holding = $this->holding($id, 'update');
        $valuation = $value->handle($holding, $request->amount(), $request->validated('valued_on'));

        return (new HoldingValuationResource($valuation->setAttribute('holding_currency', $holding->currency)))
            ->additional(['meta' => ['holding' => HoldingResource::one($holding->id)]])->response()->setStatusCode(201);
    }

    private function holding(string $id, string $ability): Holding
    {
        $holding = Holding::query()->visibleTo((string) $this->context->userId())->findOrFail($id);
        Gate::authorize($ability, $holding);

        return $holding;
    }
}
