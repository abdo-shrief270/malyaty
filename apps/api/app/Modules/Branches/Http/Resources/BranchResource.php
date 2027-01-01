<?php

namespace App\Modules\Branches\Http\Resources;

use App\Modules\Accounts\Models\Account;
use App\Modules\Branches\Models\Branch;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;

/**
 * `Branch` in the contract. Build it from one that was read withAccounts().
 *
 * @mixin Branch
 */
final class BranchResource extends JsonResource
{
    public static function one(string $id): self
    {
        return new self(Branch::query()->withAccounts()->findOrFail($id));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'code' => $this->code,
            'is_archived' => $this->is_archived,
            'accounts' => $this->accounts->map(fn (Account $account): array => ['id' => $account->id, 'name' => $account->name, 'is_archived' => $account->is_archived])->all(),
            'can' => ['update' => Gate::allows('update', $this->resource), 'delete' => Gate::allows('delete', $this->resource)],
            'created_at' => $this->created_at->toIso8601ZuluString(),
        ];
    }
}
