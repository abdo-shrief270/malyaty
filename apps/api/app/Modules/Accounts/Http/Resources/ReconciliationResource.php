<?php

namespace App\Modules\Accounts\Http\Resources;

use App\Modules\Accounts\Models\Reconciliation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Only for a member who sees the account. A list loads `adjustment` and `creator` first.
 *
 * @mixin Reconciliation
 */
final class ReconciliationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'statement_on' => $this->statement_on,
            'statement_balance' => $this->statement_balance,
            'app_balance' => $this->app_balance,
            'difference' => $this->difference,
            'note' => $this->note,
            'adjustment' => $this->adjustment === null ? null : ['transaction_id' => $this->adjustment->id, 'status' => $this->adjustment->status],
            'created_by' => $this->creator === null ? null : ['id' => $this->creator->id, 'name' => $this->creator->name],
            'created_at' => $this->created_at->toIso8601ZuluString(),
        ];
    }
}
