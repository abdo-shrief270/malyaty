<?php

namespace App\Modules\Transactions\Http\Resources;

use App\Modules\Accounts\Models\Account;
use App\Modules\Attachments\Http\Resources\AttachmentResource;
use App\Modules\Categories\Http\Resources\TagResource;
use App\Modules\Categories\Models\Tag;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Transactions\Models\Transaction;
use App\Modules\Transactions\Models\TransactionLine;
use App\Modules\Transactions\Support\Abilities;
use App\Modules\Transactions\Support\BaseAmounts;
use App\Modules\Transactions\Support\TransactionHolds;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * `Transaction` in the contract. Only for a member who may see the transaction; the other side of a transfer is checked
 * here. A list goes through load() first.
 *
 * @mixin Transaction
 */
final class TransactionResource extends JsonResource
{
    /**
     * Everything a page of the list shows, in a fixed number of queries.
     *
     * @param  Builder<Transaction>  $transactions
     * @return Builder<Transaction>
     */
    public static function load(Builder $transactions): Builder
    {
        return $transactions->with(['account', 'contact', 'creator', 'lines.category', 'tags', 'attachments', 'legs.account'])
            ->afterQuery(fn (iterable $page) => app(TransactionHolds::class)->load($page, (string) app(WorkspaceContext::class)->userId()));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $holds = $this->holds();
        $worth = $this->worthFor((string) app(WorkspaceContext::class)->userId());

        return [
            'id' => $this->id,
            'type' => $this->type,
            'direction' => $this->direction,
            'status' => $this->status,
            'account' => self::account($this->account),
            'amount' => $this->amount,
            'fx_rate' => $worth === null ? null : $this->fx_rate,
            'fx_typed' => BaseAmounts::typedOf($this->resource),
            'base_amount' => $worth,
            'occurred_on' => $this->occurred_on,
            'description' => $this->description,
            'contact' => $this->contact === null ? null : ['id' => $this->contact->id, 'name' => $this->contact->name],
            'branch_id' => $this->branch_id,
            'lines' => $this->lines->map(fn (TransactionLine $line): array => $this->line($line, $worth?->currency))->values()->all(),
            'tags' => $this->tags->map(fn (Tag $tag): array => TagResource::summary($tag))->values()->all(),
            'attachments' => AttachmentResource::ofRecord($this->resource),
            'counterpart' => $this->counterpart(),
            'source' => $this->source,
            'visibility' => $this->visibility,
            'owner_user_id' => $this->owner_user_id,
            'created_by' => $this->creator === null ? null : ['id' => $this->creator->id, 'name' => $this->creator->name],
            'voided_at' => $this->voided_at?->toIso8601ZuluString(),
            'void_reason' => $this->void_reason,
            'in_use_by' => $holds === [] ? null : ['module' => array_key_first($holds), 'message' => array_first($holds)->message],
            'can' => Abilities::of($this->resource),
            'created_at' => $this->created_at->toIso8601ZuluString(),
            'updated_at' => $this->updated_at->toIso8601ZuluString(),
        ];
    }

    /**
     * @param  string|null  $base  the base currency, or null when the caller is not told what it is worth
     * @return array<string, mixed>
     */
    private function line(TransactionLine $line, ?string $base): array
    {
        return [
            'id' => $line->id,
            'category' => $line->category?->only(['id', 'name', 'icon', 'color']),
            'amount' => Money::of($line->amount, $this->currency),
            'base_amount' => $base === null ? null : Money::of($line->base_amount, $base),
            'project_id' => $line->project_id,
            'department_id' => $line->department_id,
            'cost_center_id' => $line->cost_center_id,
            'note' => $line->note,
        ];
    }

    /**
     * @return array{is_hidden: bool, transaction_id: string|null, account: array<string, string>|null, amount: Money|null}|null
     */
    private function counterpart(): ?array
    {
        if (! $this->isTransfer()) {
            return null;
        }
        // By the visibility of that transaction, as everywhere.
        $other = $this->counterpartFor((string) app(WorkspaceContext::class)->userId());

        return [
            'is_hidden' => $other === null,
            'transaction_id' => $other?->id,
            'account' => $other === null ? null : self::account($other->account),
            'amount' => $other?->amount,
        ];
    }

    /**
     * @return array{id: string, name: string, type: string}
     */
    private static function account(Account $account): array
    {
        return ['id' => $account->id, 'name' => $account->name, 'type' => $account->type];
    }
}
