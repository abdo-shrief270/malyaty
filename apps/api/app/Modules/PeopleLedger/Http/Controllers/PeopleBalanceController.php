<?php

namespace App\Modules\PeopleLedger\Http\Controllers;

use App\Modules\Contacts\Models\Due;
use App\Modules\Contacts\Support\PrivateQuery;
use App\Modules\Kernel\Http\Pagination\CursorPage;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\PeopleLedger\Http\Resources\PersonBalanceResource;
use App\Modules\PeopleLedger\Support\PeopleBalances;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

final class PeopleBalanceController
{
    public function index(Request $request, WorkspaceContext $context, PeopleBalances $balances): JsonResponse
    {
        $context->authorize('people_ledger.view');
        Gate::authorize('viewAny', Due::class);
        $sort = $request->validate(['sort' => ['sometimes', 'nullable', Rule::in(['-amount', 'name'])]])['sort'] ?? null;

        // The cursor has a name in it.
        return PrivateQuery::run(fn () => CursorPage::respond($balances->contacts(byName: $sort === 'name'), $request, PersonBalanceResource::class, ['totals' => $balances->totals()]));
    }
}
