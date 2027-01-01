<?php

namespace App\Modules\CostCenters\Http\Resources;

use App\Modules\CostCenters\Models\AssetReminder;
use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Kernel\Entitlements\ModuleGate;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;

/**
 * `AssetReminder` in the contract. Build it from load().
 *
 * @mixin AssetReminder
 */
final class AssetReminderResource extends JsonResource
{
    /**
     * With all it needs, the nearest first, and the repeating item only when the acting member may see it.
     *
     * @param  Builder<AssetReminder>  $reminders
     * @return Builder<AssetReminder>
     */
    public static function load(Builder $reminders): Builder
    {
        $context = app(WorkspaceContext::class);
        $seesItems = $context->can('scheduled.view') && app(ModuleGate::class)->enabled('scheduled');

        return $reminders->withOdometer()->nearestFirst(app(ExchangeRates::class)->today())
            ->with(['costCenter', 'scheduledItem' => fn ($items) => $items->visibleTo((string) $context->userId())->when(! $seesItems, fn ($none) => $none->whereRaw('false'))]);
    }

    public static function one(string $id): self
    {
        return new self(self::load(AssetReminder::query())->findOrFail($id));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $today = app(ExchangeRates::class)->today();
        $item = $this->scheduledItem;

        return [
            'id' => $this->id,
            'cost_center' => $this->costCenter->only(['id', 'name', 'type']),
            'title' => $this->title,
            'state' => $this->state($today),
            'due_on' => $this->due_on,
            'days_left' => $this->daysLeft($today),
            'due_odometer' => $this->due_odometer,
            'distance_left' => $this->distanceLeft(),
            'repeat_months' => $this->repeat_months,
            'repeat_distance' => $this->repeat_distance,
            'amount' => $this->amount,
            'scheduled_item' => $item === null ? null : ['id' => $item->id, 'title' => $item->title, 'amount' => $item->amount, 'next_on' => $item->next_on],
            'last_done_on' => $this->last_done_on,
            'last_done_odometer' => $this->last_done_odometer,
            'snoozed_until' => $this->isSnoozed($today) ? $this->snoozed_until : null,
            'can' => [
                'update' => Gate::allows('update', $this->resource),
                'delete' => Gate::allows('delete', $this->resource),
                'complete' => $this->status === AssetReminder::ACTIVE && Gate::allows('complete', $this->resource),
            ],
            'created_at' => $this->created_at->toIso8601ZuluString(),
        ];
    }
}
