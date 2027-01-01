<?php

namespace App\Modules\CostCenters\Http\Resources;

use App\Modules\CostCenters\Models\AssetLog;
use App\Modules\Transactions\Support\Abilities;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;

/**
 * `AssetLog` in the contract. Build it from one that was read withExpense().
 *
 * @mixin AssetLog
 */
final class AssetLogResource extends JsonResource
{
    public static function one(string $id): self
    {
        return new self(AssetLog::query()->withExpense()->findOrFail($id));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $expense = $this->expense();
        $mayDelete = Gate::allows('delete', $this->resource);

        return [
            'id' => $this->id,
            'logged_on' => $this->logged_on,
            'odometer' => $this->odometer,
            'fuel_liters' => $this->fuel_liters !== null && str_ends_with($this->fuel_liters, '.00') ? substr($this->fuel_liters, 0, -3) : $this->fuel_liters,
            'is_full_tank' => $this->is_full_tank,
            'note' => $this->note,
            'expense' => $expense === null || $this->transaction === null ? null : [
                'transaction_id' => $this->transaction->id, 'amount' => $expense, 'total' => $this->transaction->amount, 'status' => $this->transaction->status,
            ],
            'can' => [
                'update' => Gate::allows('update', $this->resource),
                'delete' => $mayDelete,
                'cancel_transaction' => $mayDelete && $expense !== null && $this->transaction !== null && Abilities::of($this->transaction)['void'],
            ],
            'created_at' => $this->created_at->toIso8601ZuluString(),
        ];
    }
}
