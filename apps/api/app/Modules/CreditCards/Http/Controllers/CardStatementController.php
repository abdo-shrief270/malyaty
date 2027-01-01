<?php

namespace App\Modules\CreditCards\Http\Controllers;

use App\Modules\CreditCards\Http\Resources\CardStatementResource;
use App\Modules\CreditCards\Models\CardStatement;
use App\Modules\CreditCards\Models\CreditCard;
use App\Modules\CreditCards\Support\CardLedger;
use App\Modules\CreditCards\Support\Cards;
use App\Modules\Kernel\Http\Pagination\CursorPage;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

final class CardStatementController
{
    public function index(Request $request, string $id, Cards $cards, WorkspaceContext $context): JsonResponse
    {
        Gate::authorize('viewAny', CreditCard::class);
        $account = $cards->account($id);
        $request->attributes->set(CardStatementResource::LEDGER, CardLedger::read([$account->id => CardLedger::FROM_THE_BEGINNING], $context)[$account->id]);

        return CursorPage::respond(CardStatement::query()->where('account_id', $account->id)->orderByDesc('period_end_on'), $request, CardStatementResource::class);
    }
}
