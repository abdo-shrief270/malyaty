<?php

namespace App\Modules\Holdings\Http\Resources;

use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Holdings\Models\Holding;
use App\Modules\Holdings\Support\HoldingWorth;
use App\Modules\Holdings\Support\Payout;
use App\Modules\Holdings\Support\PayoutPlan;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;
use LogicException;

/**
 * `Holding` in the contract. Build it from load(), and as a collection, which works out what all of them are worth at once.
 *
 * @mixin Holding
 */
final class HoldingResource extends JsonResource
{
    /**
     * With the account it pays into and its plan, when the acting member may see them.
     *
     * @param  Builder<Holding>  $holdings
     * @return Builder<Holding>
     */
    public static function load(Builder $holdings): Builder
    {
        $userId = (string) app(WorkspaceContext::class)->userId();

        return $holdings->with(['payoutAccount' => fn ($account) => $account->visibleTo($userId), 'scheduledItem' => fn ($item) => $item->visibleTo($userId)]);
    }

    public static function one(string $id): self
    {
        return self::of(self::load(Holding::query())->findOrFail($id));
    }

    public static function of(Holding $holding): self
    {
        app(HoldingWorth::class)->give([$holding]);

        return new self($holding);
    }

    /**
     * @param  iterable<Holding>  $resource
     */
    public static function collection($resource): AnonymousResourceCollection
    {
        app(HoldingWorth::class)->give($resource);

        return parent::collection($resource);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $worth = $this->resource->worth ?? throw new LogicException('What a holding is worth comes from of() or collection().');

        return [
            'id' => $this->id,
            'type' => $this->type,
            'name' => $this->name,
            'visibility' => $this->visibility,
            'currency' => $this->currency,
            'worth' => ['amount' => $worth->amount, 'base' => $worth->base, 'basis' => $worth->basis, 'on' => $worth->on, 'price_per_gram' => $worth->perGram],
            'grams' => self::short($this->grams),
            'karat' => $this->karat,
            'purchase_amount' => $this->purchase(),
            'purchased_on' => $this->purchased_on,
            'return_rate' => self::short($this->return_rate),
            'matures_on' => $this->matures_on,
            'payout' => $this->payout_frequency === null ? null : $this->payout($this->payout_frequency),
            'is_zakatable' => $this->is_zakatable,
            'is_archived' => $this->resource->isArchived(),
            'ended_on' => $this->ended_on,
            'can' => [
                'update' => Gate::allows('update', $this->resource),
                'delete' => Gate::allows('delete', $this->resource),
                'change_visibility' => Gate::allows('changeVisibility', $this->resource),
            ],
            'created_at' => $this->created_at->toIso8601ZuluString(),
        ];
    }

    /**
     * @return array<string, Money|string|bool|array<string, mixed>|null>
     */
    private function payout(string $frequency): array
    {
        $item = $this->scheduledItem;

        return [
            'frequency' => $frequency,
            'amount' => Payout::amount($this->resource),
            'is_typed' => $this->payout_amount !== null,
            'next_on' => $this->resource->isArchived() ? null : Payout::next($this->resource, app(ExchangeRates::class)->today()),
            'account' => $this->payoutAccount?->only(['id', 'name']),
            'status' => app(PayoutPlan::class)->statusOf($this->resource, $item !== null),
            'scheduled_item_id' => $item?->id,
        ];
    }

    /** Without the zeros the column adds. */
    private static function short(?string $number): ?string
    {
        return $number === null || ! str_contains($number, '.') ? $number : rtrim(rtrim($number, '0'), '.');
    }
}
