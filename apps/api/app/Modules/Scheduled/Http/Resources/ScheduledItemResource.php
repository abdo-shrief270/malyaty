<?php

namespace App\Modules\Scheduled\Http\Resources;

use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Kernel\Money\Money;
use App\Modules\Scheduled\Models\ScheduledItem;
use App\Modules\Scheduled\Support\Plan;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;

/**
 * `ScheduledItem` in the contract, for a member who sees the item. Read it through load() or make it with one().
 *
 * @mixin ScheduledItem
 */
final class ScheduledItemResource extends JsonResource
{
    /**
     * @param  Builder<ScheduledItem>  $items
     * @return Builder<ScheduledItem>
     */
    public static function load(Builder $items): Builder
    {
        $today = app(ExchangeRates::class)->today();

        return $items->select('scheduled_items.*')->withContinuesOn($today)->withProgress($today)->with(['account', 'category', 'contact']);
    }

    public static function one(ScheduledItem $item): self
    {
        return new self(self::load(ScheduledItem::query())->findOrFail($item->id));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $mayUpdate = Gate::allows('update', $this->resource);

        return [
            'id' => $this->id,
            'kind' => $this->kind,
            'direction' => $this->direction,
            'title' => $this->title,
            'amount' => $this->amount,
            'amount_is_estimate' => $this->isEstimate(),
            'plan' => $this->isPaidInParts() ? $this->plan() : null,
            'account' => ['id' => $this->account->id, 'name' => $this->account->name, 'type' => $this->account->type],
            'category' => $this->category?->only(['id', 'name', 'icon', 'color']),
            'contact' => $this->contact?->only(['id', 'name']),
            'schedule' => [
                'frequency' => $this->frequency,
                'interval' => $this->interval,
                'starts_on' => $this->starts_on,
                'ends_on' => $this->ends_on,
                'total_occurrences' => $this->total_occurrences,
                'last_on' => $this->schedule()->last(),
                'continues_on' => $this->getAttribute('continues_on'),
            ],
            'next_on' => $this->next_on,
            'posting_mode' => $this->posting_mode,
            'status' => $this->status,
            'visibility' => $this->visibility,
            'can' => [
                'update' => $mayUpdate,
                'pause' => $mayUpdate && $this->status === ScheduledItem::ACTIVE,
                'resume' => $mayUpdate && $this->status === ScheduledItem::PAUSED,
                'settle_early' => $mayUpdate && in_array($this->kind, ScheduledItem::DEBTS, true) && $this->status !== ScheduledItem::COMPLETED,
                'delete' => Gate::allows('delete', $this->resource),
            ],
            'created_at' => $this->created_at->toIso8601ZuluString(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function plan(): array
    {
        return [
            'count' => Plan::count($this->resource),
            'paid' => $this->paid_before + (int) $this->getAttribute('paid_count'),
            'paid_before' => $this->paid_before,
            'total' => $this->total,
            'left' => Money::of((int) $this->getAttribute('left_amount'), $this->currency),
            'to_settle' => in_array($this->kind, ScheduledItem::DEBTS, true) ? Money::of((int) $this->getAttribute('to_settle'), $this->currency) : null,
            'is_fixed' => (bool) $this->getAttribute('is_fixed'),
            'loan' => $this->kind !== ScheduledItem::LOAN ? null : ['principal' => $this->total, 'annual_rate' => self::rate((string) $this->annual_rate), 'method' => $this->rate_method],
            'fee' => $this->fee,
            'gameya' => $this->kind !== ScheduledItem::GAMEYA ? null : ['turn' => $this->turn, 'turn_on' => Plan::turnOn($this->resource), 'payout' => $this->total],
        ];
    }

    /** As somebody would write it: `18.5` for 18.5000. */
    private static function rate(string $decimal): string
    {
        return str_contains($decimal, '.') ? rtrim(rtrim($decimal, '0'), '.') : $decimal;
    }
}
