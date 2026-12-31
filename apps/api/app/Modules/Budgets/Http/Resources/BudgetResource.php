<?php

namespace App\Modules\Budgets\Http\Resources;

use App\Modules\Budgets\Models\Budget;
use App\Modules\Budgets\Support\BudgetBook;
use App\Modules\Budgets\Support\ExpenseCategories;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;

/**
 * `Budget` in the contract. Load `amounts` and `category` first (Budget::SHOWN).
 *
 * @mixin Budget
 */
final class BudgetResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $category = $this->resource->isOfCategory() ? $this->category : null;

        return [
            'id' => $this->id,
            'scope_type' => $this->scope_type,
            'scope_id' => $this->scope_id,
            'category' => $category === null ? null : ExpenseCategories::describe($category),
            'period' => $this->period,
            'amount' => $this->resource->amountIn(max(app(BudgetBook::class)->month(), $this->resource->firstMonth())),
            'rollover' => $this->rollover,
            'alert_thresholds' => $this->alert_thresholds,
            'starts_on' => $this->starts_on,
            'ends_on' => $this->ends_on,
            'can' => ['update' => Gate::allows('update', $this->resource), 'delete' => Gate::allows('delete', $this->resource)],
        ];
    }
}
