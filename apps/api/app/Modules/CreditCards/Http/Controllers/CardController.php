<?php

namespace App\Modules\CreditCards\Http\Controllers;

use App\Modules\CreditCards\Actions\SaveCard;
use App\Modules\CreditCards\Http\Requests\SaveCardRequest;
use App\Modules\CreditCards\Http\Resources\CardResource;
use App\Modules\CreditCards\Models\CreditCard;
use App\Modules\CreditCards\Support\Cards;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

final class CardController
{
    public function __construct(private readonly Cards $cards) {}

    public function index(WorkspaceContext $context): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', CreditCard::class);

        return CardResource::collection($this->cards->visibleTo((string) $context->userId()));
    }

    public function show(string $id): CardResource
    {
        Gate::authorize('viewAny', CreditCard::class);

        return new CardResource($this->cards->one($this->cards->account($id)));
    }

    public function save(SaveCardRequest $request, string $id, SaveCard $save): CardResource
    {
        $account = $this->cards->account($id);
        Gate::authorize('change', [CreditCard::class, $account]);
        $save->handle($account, $request->settings());

        return $this->show($id);
    }
}
