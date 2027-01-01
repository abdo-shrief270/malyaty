<?php

namespace App\Modules\Branches\Http\Controllers;

use App\Modules\Branches\Actions\DeleteBranch;
use App\Modules\Branches\Actions\SaveBranch;
use App\Modules\Branches\Actions\SetBranchAccounts;
use App\Modules\Branches\Http\Requests\BranchesSummaryRequest;
use App\Modules\Branches\Http\Requests\ListBranchesRequest;
use App\Modules\Branches\Http\Requests\SaveBranchRequest;
use App\Modules\Branches\Http\Requests\SetBranchAccountsRequest;
use App\Modules\Branches\Http\Resources\BranchResource;
use App\Modules\Branches\Models\Branch;
use App\Modules\Branches\Support\BranchFlows;
use App\Modules\Transactions\Models\Transaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

final class BranchController
{
    public function index(ListBranchesRequest $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', Branch::class);
        $isArchived = $request->isArchived();

        return BranchResource::collection(Branch::query()->withAccounts()
            ->when($isArchived !== null, fn (Builder $branches) => $branches->where('is_archived', $isArchived))->orderBy('id')->get());
    }

    public function store(SaveBranchRequest $request, SaveBranch $save): JsonResponse
    {
        Gate::authorize('create', Branch::class);

        return BranchResource::one($save->handle(null, $request->validated())->id)->response()->setStatusCode(201);
    }

    public function update(SaveBranchRequest $request, string $id, SaveBranch $save): BranchResource
    {
        return BranchResource::one($save->handle($this->branch($id, 'update'), $request->validated())->id);
    }

    public function accounts(SetBranchAccountsRequest $request, string $id, SetBranchAccounts $set): BranchResource
    {
        $set->handle($this->branch($id, 'update'), $request->accountIds());

        return BranchResource::one($id);
    }

    public function destroy(string $id, DeleteBranch $delete): Response
    {
        $delete->handle($this->branch($id, 'delete'));

        return response()->noContent();
    }

    public function summary(BranchesSummaryRequest $request, BranchFlows $flows): JsonResponse
    {
        Gate::authorize('viewAny', Branch::class);
        Gate::authorize('viewAny', Transaction::class);
        $period = $request->period();
        $byBranch = $flows->in($period);
        $branches = Branch::query()->withAccounts()->where(fn (Builder $shown) => $shown->where('is_archived', false)->orWhereIn('id', array_filter(array_keys($byBranch))))->orderBy('id')->get();

        return response()->json(['data' => [
            'period' => $period->toArray(),
            'branches' => $branches->map(fn (Branch $branch): array => ['branch' => new BranchResource($branch), 'flow' => $byBranch[$branch->id] ?? $flows->nothing()])->all(),
            'without' => $byBranch[''],
        ]]);
    }

    private function branch(string $id, string $ability): Branch
    {
        $branch = Branch::query()->findOrFail($id);
        Gate::authorize($ability, $branch);

        return $branch;
    }
}
