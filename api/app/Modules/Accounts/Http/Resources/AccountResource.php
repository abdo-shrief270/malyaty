<?php

namespace App\Modules\Accounts\Http\Resources;

use App\Modules\Accounts\Models\Account;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;

/**
 * @mixin Account
 */
final class AccountResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $holder = $this->holder_user_id === null ? null : $this->holder;
        $update = Gate::allows('update', $this->resource);

        return [
            'id' => $this->id,
            'type' => $this->type,
            'name' => $this->name,
            'currency' => $this->currency,
            'opening_balance' => $this->opening_balance->toArray(),
            'opening_on' => $this->opening_on->toDateString(),
            'current_balance' => $this->current_balance->toArray(),
            'institution' => $this->institution,
            'last_four' => $this->last_four,
            'visibility' => $this->visibility,
            'owner_user_id' => $this->owner_user_id,
            'holder' => $holder === null ? null : ['id' => $holder->id, 'name' => $holder->name],
            'include_in_safe_to_spend' => $this->include_in_safe_to_spend,
            'is_archived' => $this->is_archived,
            'sort' => $this->sort,
            'can' => [
                'update' => $update,
                'delete' => Gate::allows('delete', $this->resource),
                'archive' => $update,
                'change_visibility' => Gate::allows('changeVisibility', $this->resource),
                'reconcile' => ! $this->is_archived && Gate::allows('reconcile', $this->resource),
            ],
            'created_at' => $this->created_at->toIso8601ZuluString(),
        ];
    }
}
