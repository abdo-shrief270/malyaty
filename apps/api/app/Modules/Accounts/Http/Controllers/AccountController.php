<?php

namespace App\Modules\Accounts\Http\Controllers;

use App\Modules\Accounts\Actions\ArchiveAccount;
use App\Modules\Accounts\Actions\CreateAccount;
use App\Modules\Accounts\Actions\DeleteAccount;
use App\Modules\Accounts\Actions\SwitchOnModulesForAccount;
use App\Modules\Accounts\Actions\UpdateAccount;
use App\Modules\Accounts\Http\Requests\ListAccountsRequest;
use App\Modules\Accounts\Http\Requests\SaveAccountRequest;
use App\Modules\Accounts\Http\Resources\AccountResource;
use App\Modules\Accounts\Models\Account;
use App\Modules\Accounts\Support\AccountTotals;
use App\Modules\Kernel\Http\Pagination\CursorPage;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

final class AccountController
{
    public function __construct(private readonly WorkspaceContext $context) {}

    public function index(ListAccountsRequest $request, AccountTotals $totals): JsonResponse
    {
        Gate::authorize('viewAny', Account::class);

        $accounts = Account::query()->visibleTo((string) $this->context->userId())->where($request->filters());

        return CursorPage::respond(
            (clone $accounts)->with('holder')->orderBy('sort'),
            $request,
            AccountResource::class,
            ['totals' => $totals->of($accounts)],
        );
    }

    public function show(string $id): AccountResource
    {
        $account = $this->account($id);
        Gate::authorize('view', $account);

        return new AccountResource($account);
    }

    public function store(SaveAccountRequest $request, CreateAccount $create, SwitchOnModulesForAccount $switchOn): JsonResponse
    {
        Gate::authorize('create', Account::class);

        $account = $create->handle([
            ...$request->fields(),
            'type' => $request->string('type')->toString(),
            'name' => $request->string('name')->toString(),
            'currency' => $request->string('currency')->toString(),
        ]);

        return (new AccountResource($account))
            ->additional(['meta' => ['modules_enabled' => $switchOn->handle($account)]])
            ->response()->setStatusCode(201);
    }

    public function update(SaveAccountRequest $request, string $id, UpdateAccount $update): AccountResource
    {
        $account = $this->account($id);
        $data = $request->fields();
        Gate::authorize('update', $account);
        if (($data['visibility'] ?? $account->visibility) !== $account->visibility) {
            Gate::authorize('changeVisibility', $account);
        }

        return new AccountResource($update->handle($account, $data));
    }

    public function archive(string $id, ArchiveAccount $archive): AccountResource
    {
        $account = $this->account($id);
        Gate::authorize('update', $account);

        return new AccountResource($archive->handle($account));
    }

    public function destroy(string $id, DeleteAccount $delete): Response
    {
        $account = $this->account($id);
        Gate::authorize('delete', $account);
        $delete->handle($account);

        return response()->noContent();
    }

    /** Somebody else's private account is not there: 404, as for an id that does not exist. */
    private function account(string $id): Account
    {
        return Account::query()->visibleTo((string) $this->context->userId())->findOrFail($id);
    }
}
