<?php

namespace App\Modules\Transactions\Http\Controllers;

use App\Modules\Kernel\Http\Pagination\CursorPage;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Transactions\Actions\ChangeManyTransactions;
use App\Modules\Transactions\Actions\CreateTransaction;
use App\Modules\Transactions\Actions\CreateTransfer;
use App\Modules\Transactions\Actions\DeleteTransaction;
use App\Modules\Transactions\Actions\PostTransaction;
use App\Modules\Transactions\Actions\SubmitTransaction;
use App\Modules\Transactions\Actions\UpdateTransaction;
use App\Modules\Transactions\Actions\VoidTransaction;
use App\Modules\Transactions\Http\Requests\BulkTransactionsRequest;
use App\Modules\Transactions\Http\Requests\ListTransactionsRequest;
use App\Modules\Transactions\Http\Requests\VoidTransactionRequest;
use App\Modules\Transactions\Http\Resources\TransactionResource;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Support\EntryInput;
use App\Modules\Transactions\Support\ManyRows;
use App\Modules\Transactions\Support\TransactionTotals;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

final class TransactionController
{
    public function __construct(private readonly WorkspaceContext $context) {}

    public function index(ListTransactionsRequest $request, TransactionTotals $totals): JsonResponse
    {
        Gate::authorize('viewAny', Transaction::class);

        $transactions = $request->filter(Transaction::query()->visibleTo((string) $this->context->userId()));

        // The page too: with a filter over the lines or tags it reads as many rows as the sums.
        return ManyRows::read(fn () => CursorPage::respond(
            TransactionResource::load(clone $transactions)->orderByDesc('occurred_on'),
            $request,
            TransactionResource::class,
            ['totals' => $totals->of($transactions)],
        ));
    }

    public function show(string $id): TransactionResource
    {
        $transaction = $this->transaction($id);
        Gate::authorize('view', $transaction);

        return new TransactionResource($transaction);
    }

    public function store(Request $request, CreateTransaction $create): JsonResponse
    {
        Gate::authorize('create', Transaction::class);

        return $this->created($create->handle(EntryInput::newEntry($request->all())));
    }

    public function transfer(Request $request, CreateTransfer $create): JsonResponse
    {
        Gate::authorize('create', Transaction::class);

        return $this->created($create->handle(EntryInput::newTransfer($request->all())));
    }

    public function update(Request $request, string $id, UpdateTransaction $update): TransactionResource
    {
        $transaction = $this->transaction($id);
        Gate::authorize('update', $transaction);

        return new TransactionResource($update->handle($transaction, EntryInput::change($transaction, $request->all())));
    }

    public function post(string $id, PostTransaction $post): TransactionResource
    {
        $transaction = $this->transaction($id);
        Gate::authorize('update', $transaction);

        return new TransactionResource($post->handle($transaction));
    }

    public function submit(string $id, SubmitTransaction $submit): TransactionResource
    {
        $transaction = $this->transaction($id);
        Gate::authorize('update', $transaction);

        return new TransactionResource($submit->handle($transaction));
    }

    public function void(VoidTransactionRequest $request, string $id, VoidTransaction $void): TransactionResource
    {
        $transaction = $this->transaction($id);
        Gate::authorize('delete', $transaction);

        return new TransactionResource($void->handle($transaction, $request->string('reason')->toString()));
    }

    public function destroy(string $id, DeleteTransaction $delete): Response
    {
        $transaction = $this->transaction($id);
        Gate::authorize('delete', $transaction);
        $delete->handle($transaction);

        return response()->noContent();
    }

    public function bulk(BulkTransactionsRequest $request, ChangeManyTransactions $change): JsonResponse
    {
        Gate::authorize('viewAny', Transaction::class);
        $action = $request->string('action')->toString();
        $change->handle($request->ids(), $action, $request->with());

        return new JsonResponse(['data' => ['action' => $action, 'ids' => $request->ids()]]);
    }

    private function created(Transaction $transaction): JsonResponse
    {
        return (new TransactionResource($transaction))->response()->setStatusCode(201);
    }

    /** Somebody else's private transaction is not there: 404, as for an id that does not exist. */
    private function transaction(string $id): Transaction
    {
        return Transaction::query()->visibleTo((string) $this->context->userId())->findOrFail($id);
    }
}
