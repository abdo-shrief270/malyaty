<?php

namespace App\Modules\PeopleLedger\Http\Controllers;

use App\Modules\Contacts\Models\Due;
use App\Modules\Contacts\Support\DueHolds;
use App\Modules\Contacts\Support\DueTotals;
use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Http\Pagination\CursorPage;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\PeopleLedger\Actions\CancelLoan;
use App\Modules\PeopleLedger\Actions\CreateLoan;
use App\Modules\PeopleLedger\Http\Requests\CreateLoanRequest;
use App\Modules\PeopleLedger\Http\Requests\ListLoansRequest;
use App\Modules\PeopleLedger\Http\Resources\LoanResource;
use App\Modules\PeopleLedger\Support\Loans;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Support\EntryInput;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

final class LoanController
{
    public function __construct(private readonly WorkspaceContext $context) {}

    public function index(ListLoansRequest $request, ExchangeRates $rates, DueTotals $totals, DueHolds $holds): JsonResponse
    {
        $this->authorizeView();
        $loans = $request->loans($rates->today());

        return CursorPage::respond(
            (clone $loans)->withWaiting()->with(['contact', 'attachments'])->afterQuery(Loans::loadTransactions(...))->afterQuery($holds->load(...))->orderBy(...$request->order()),
            $request,
            LoanResource::class,
            ['totals' => $totals->of($loans)],
        );
    }

    public function show(string $id): LoanResource
    {
        $this->authorizeView();

        return LoanResource::one(Loans::query()->findOrFail($id));
    }

    public function store(CreateLoanRequest $request, CreateLoan $create): JsonResponse
    {
        $this->context->authorize('people_ledger.create');
        Gate::authorize('create', Due::class);
        $data = $request->loan();
        if (isset($data['account_id'])) {
            Gate::authorize('create', Transaction::class);
        }

        return LoanResource::one($create->handle($data)->refresh())->response()->setStatusCode(201);
    }

    public function cancel(Request $request, string $id, CancelLoan $cancel): LoanResource
    {
        $loan = Loans::query()->findOrFail($id);
        Gate::authorize('view', $loan);
        if (! LoanResource::mayCancel($loan)) {
            throw ApiException::forbidden();
        }
        $data = $request->validate(['reason' => ['sometimes', 'nullable', 'bail', 'string', 'max:500', EntryInput::LINE]]);

        return LoanResource::one($cancel->handle($loan, $data['reason'] ?? null)->refresh());
    }

    private function authorizeView(): void
    {
        $this->context->authorize('people_ledger.view');
        Gate::authorize('viewAny', Due::class);
    }
}
