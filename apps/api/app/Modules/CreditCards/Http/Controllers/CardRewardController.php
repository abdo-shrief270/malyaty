<?php

namespace App\Modules\CreditCards\Http\Controllers;

use App\Modules\CreditCards\Actions\AddReward;
use App\Modules\CreditCards\Actions\RemoveReward;
use App\Modules\CreditCards\Http\Requests\AddRewardRequest;
use App\Modules\CreditCards\Http\Resources\CardRewardResource;
use App\Modules\CreditCards\Models\CardReward;
use App\Modules\CreditCards\Models\CreditCard;
use App\Modules\CreditCards\Support\Cards;
use App\Modules\Kernel\Http\Pagination\CursorPage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

final class CardRewardController
{
    public function __construct(private readonly Cards $cards) {}

    public function index(Request $request, string $id): JsonResponse
    {
        Gate::authorize('viewAny', CreditCard::class);

        return CursorPage::respond(CardReward::query()->where('account_id', $this->cards->account($id)->id)->orderByDesc('earned_on'), $request, CardRewardResource::class);
    }

    public function store(AddRewardRequest $request, string $id, AddReward $add): JsonResponse
    {
        $account = $this->cards->account($id);
        Gate::authorize('change', [CreditCard::class, $account]);

        return (new CardRewardResource($add->handle($account, $request->reward())))->response()->setStatusCode(201);
    }

    public function destroy(string $id, string $reward, RemoveReward $remove): Response
    {
        $account = $this->cards->account($id);
        Gate::authorize('change', [CreditCard::class, $account]);
        $remove->handle($account, Str::lower($reward));

        return response()->noContent();
    }
}
