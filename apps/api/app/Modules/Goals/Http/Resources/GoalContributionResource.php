<?php

namespace App\Modules\Goals\Http\Resources;

use App\Modules\Goals\Models\GoalContribution;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Transactions\Models\Transaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;

/**
 * `GoalContribution` in the contract. Build it from load().
 *
 * @mixin GoalContribution
 */
final class GoalContributionResource extends JsonResource
{
    /**
     * With all it needs, and the transaction only when the acting member may see it. Whether it counts is the same for everybody.
     *
     * @param  Builder<GoalContribution>  $contributions
     * @return Builder<GoalContribution>
     */
    public static function load(Builder $contributions): Builder
    {
        return $contributions->withExists(['transaction as is_posted' => fn ($transaction) => $transaction->where('status', Transaction::POSTED)])
            ->with(['goal:id,currency', 'creator:id,name', 'transaction' => fn ($transaction) => $transaction->visibleTo((string) app(WorkspaceContext::class)->userId())]);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'amount' => Money::of($this->amount, $this->goal->currency),
            'contributed_on' => $this->contributed_on,
            'note' => $this->note,
            'transaction_id' => $this->transaction?->id,
            'counts' => $this->transaction_id === null || $this->is_posted,
            'created_by' => $this->creator?->only(['id', 'name']),
            'can' => ['delete' => Gate::allows('delete', $this->resource)],
            'created_at' => $this->created_at->toIso8601ZuluString(),
        ];
    }
}
