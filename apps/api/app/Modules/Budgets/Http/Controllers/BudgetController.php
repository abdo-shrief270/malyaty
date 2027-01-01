<?php

namespace App\Modules\Budgets\Http\Controllers;

use App\Modules\Budgets\Actions\EndBudget;
use App\Modules\Budgets\Actions\SaveBudget;
use App\Modules\Budgets\Actions\SaveCategoryLimits;
use App\Modules\Budgets\Http\Requests\MonthRequest;
use App\Modules\Budgets\Http\Requests\SaveBudgetRequest;
use App\Modules\Budgets\Http\Requests\SaveCategoryLimitsRequest;
use App\Modules\Budgets\Http\Resources\BudgetResource;
use App\Modules\Budgets\Models\Budget;
use App\Modules\Budgets\Support\BudgetBook;
use App\Modules\Budgets\Support\HeldMode;
use App\Modules\Budgets\Support\MonthStatus;
use App\Modules\Kernel\Http\Pagination\CursorPage;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

final class BudgetController
{
    public function __construct(private readonly BudgetBook $book, private readonly WorkspaceContext $context) {}

    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Budget::class);
        $month = $this->book->month();
        $budgets = Budget::query()->ofScopes()->notOverBefore($month)->with(Budget::SHOWN)
            ->when($this->book->modeIn($month)->mode !== HeldMode::LIMITS, fn ($query) => $query->where('scope_type', '<>', Budget::CATEGORY));

        return CursorPage::respond($budgets, $request, BudgetResource::class);
    }

    public function status(MonthRequest $request, MonthStatus $status): JsonResponse
    {
        Gate::authorize('viewAny', Budget::class);

        return new JsonResponse(['data' => $status->status($request->month())]);
    }

    public function show(string $id): BudgetResource
    {
        $budget = $this->budget($id, 'view');
        if ($budget->isOfCategory()) {
            $this->book->require(HeldMode::LIMITS);
        }

        return new BudgetResource($budget);
    }

    public function store(SaveBudgetRequest $request, SaveBudget $save): JsonResponse
    {
        Gate::authorize('create', Budget::class);

        return new BudgetResource($save->handle(null, $request->fields()))->response()->setStatusCode(201);
    }

    public function update(SaveBudgetRequest $request, string $id, SaveBudget $save): BudgetResource
    {
        return new BudgetResource($save->handle($this->budget($id, 'update'), $request->fields()));
    }

    public function destroy(string $id, EndBudget $end): Response
    {
        $end->handle($this->budget($id, 'delete'));

        return response()->noContent();
    }

    public function saveLimits(SaveCategoryLimitsRequest $request, SaveCategoryLimits $save, MonthStatus $status): JsonResponse
    {
        $this->context->authorize('budgets.manage');
        $save->handle($request->limits());

        return new JsonResponse(['data' => $status->status($this->book->month())]);
    }

    private function budget(string $id, string $ability): Budget
    {
        $budget = Budget::query()->ofScopes()->notOverBefore($this->book->month())->with(Budget::SHOWN)->findOrFail($id);
        Gate::authorize($ability, $budget);

        return $budget;
    }
}
