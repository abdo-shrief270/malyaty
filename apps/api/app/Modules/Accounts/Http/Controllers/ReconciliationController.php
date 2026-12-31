<?php

namespace App\Modules\Accounts\Http\Controllers;

use App\Modules\Accounts\Actions\ReconcileAccount;
use App\Modules\Accounts\Http\Requests\AccountBalanceRequest;
use App\Modules\Accounts\Http\Requests\ReconcileAccountRequest;
use App\Modules\Accounts\Http\Resources\ReconciliationResource;
use App\Modules\Accounts\Models\Account;
use App\Modules\Accounts\Models\Reconciliation;
use App\Modules\Accounts\Support\BalanceOnDay;
use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Kernel\Http\Pagination\CursorPage;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

final class ReconciliationController
{
    public function __construct(private readonly WorkspaceContext $context) {}

    public function balance(AccountBalanceRequest $request, string $id, BalanceOnDay $balances, ExchangeRates $rates): JsonResponse
    {
        $account = $this->account($id);
        $day = $request->day() ?? $rates->today();

        $waiting = Reconciliation::query()->where('account_id', $account->id)->waiting()->with('adjustment')->first();

        return new JsonResponse(['data' => [
            'on' => $day,
            'balance' => $balances->of($account, $day),
            'waiting_adjustment' => $waiting?->adjustment === null ? null : [
                'transaction_id' => $waiting->adjustment->id,
                'status' => $waiting->adjustment->status,
                'statement_on' => $waiting->statement_on,
                'difference' => $waiting->difference,
            ],
        ]]);
    }

    public function store(ReconcileAccountRequest $request, string $id, ReconcileAccount $reconcile): JsonResponse
    {
        $account = $this->account($id);
        Gate::authorize('reconcile', $account);

        return (new ReconciliationResource($reconcile->handle($account, $request->fields())))->response()->setStatusCode(201);
    }

    public function index(Request $request, string $id): JsonResponse
    {
        $account = $this->account($id);

        // Newest first is the order of the ids.
        return CursorPage::respond(
            Reconciliation::query()->where('account_id', $account->id)->with(['adjustment', 'creator']),
            $request,
            ReconciliationResource::class,
        );
    }

    /** Somebody else's private account is not there, and neither is its history: 404. */
    private function account(string $id): Account
    {
        $account = Account::query()->visibleTo((string) $this->context->userId())->findOrFail($id);
        Gate::authorize('view', $account);

        return $account;
    }
}
