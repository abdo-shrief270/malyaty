<?php

namespace App\Modules\SharedExpenses\Http\Controllers;

use App\Modules\Kernel\Http\Pagination\CursorPage;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\SharedExpenses\Actions\CreateSharedExpense;
use App\Modules\SharedExpenses\Actions\RemoveSharedExpense;
use App\Modules\SharedExpenses\Actions\UpdateSharedExpense;
use App\Modules\SharedExpenses\Http\Requests\ListSharedExpensesRequest;
use App\Modules\SharedExpenses\Http\Requests\SaveSharedExpenseRequest;
use App\Modules\SharedExpenses\Http\Resources\SharedExpenseResource;
use App\Modules\SharedExpenses\Models\SharedExpense;
use App\Modules\Transactions\Models\Transaction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

final class SharedExpenseController
{
    public function __construct(private readonly WorkspaceContext $context) {}

    public function index(ListSharedExpensesRequest $request): JsonResponse
    {
        Gate::authorize('viewAny', SharedExpense::class);

        return CursorPage::respond($request->sharedExpenses((string) $this->context->userId())->with(SharedExpenseResource::relations()), $request, SharedExpenseResource::class);
    }

    public function show(string $id): SharedExpenseResource
    {
        Gate::authorize('viewAny', SharedExpense::class);

        return SharedExpenseResource::one($this->sharedExpense($id));
    }

    public function store(SaveSharedExpenseRequest $request, CreateSharedExpense $create): JsonResponse
    {
        Gate::authorize('create', SharedExpense::class);
        $data = $request->newSplit();
        if (! isset($data['transaction_id'])) {
            Gate::authorize('create', Transaction::class);
        } elseif (($transaction = Transaction::query()->visibleTo((string) $this->context->userId())->find($data['transaction_id'])) !== null) {
            // One they do not see is refused by the Action, as one that is not there.
            Gate::authorize('update', $transaction);
        }

        return SharedExpenseResource::one($create->handle($data)->refresh())->response()->setStatusCode(201);
    }

    public function update(SaveSharedExpenseRequest $request, string $id, UpdateSharedExpense $update): SharedExpenseResource
    {
        $split = $this->sharedExpense($id);
        Gate::authorize('update', $split);

        return SharedExpenseResource::one($update->handle($split, $request->change())->refresh());
    }

    public function destroy(Request $request, string $id, RemoveSharedExpense $remove): Response
    {
        $split = $this->sharedExpense($id);
        $request->validate(['cancel_transaction' => ['sometimes', 'nullable', Rule::in(['true', 'false', '1', '0'])]]);
        $isCancelled = $request->boolean('cancel_transaction');
        Gate::authorize($isCancelled ? 'cancel' : 'delete', $split);
        $remove->handle($split, $isCancelled);

        return response()->noContent();
    }

    /** One from somebody else's private account is not there: 404, as for an id that does not exist. */
    private function sharedExpense(string $id): SharedExpense
    {
        return SharedExpense::query()->visibleTo((string) $this->context->userId())->findOrFail($id);
    }
}
