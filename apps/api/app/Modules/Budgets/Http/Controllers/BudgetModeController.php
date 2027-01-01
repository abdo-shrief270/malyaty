<?php

namespace App\Modules\Budgets\Http\Controllers;

use App\Modules\Budgets\Actions\SwitchBudgetMode;
use App\Modules\Budgets\Http\Requests\SetBudgetModeRequest;
use App\Modules\Budgets\Support\BudgetBook;
use App\Modules\Budgets\Support\GroupStatus;
use App\Modules\Budgets\Support\HeldMode;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Http\JsonResponse;

final class BudgetModeController
{
    public function __invoke(SetBudgetModeRequest $request, WorkspaceContext $context, SwitchBudgetMode $switch, BudgetBook $book): JsonResponse
    {
        $context->authorize('budgets.manage');
        $held = $switch->handle($request->validated('mode'), $request->targets());

        return new JsonResponse(['data' => [
            'mode' => $held->mode,
            'since' => $held->since,
            'targets' => $held->mode === HeldMode::PERCENTAGE ? GroupStatus::targets($book->month()) : null,
        ]]);
    }
}
