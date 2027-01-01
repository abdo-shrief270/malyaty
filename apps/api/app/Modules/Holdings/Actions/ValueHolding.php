<?php

namespace App\Modules\Holdings\Actions;

use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Holdings\Models\Holding;
use App\Modules\Holdings\Models\HoldingValuation;
use App\Modules\Holdings\Support\Refused;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Support\Facades\DB;

/** Says what a holding was worth on a day. One estimate a day: another takes its place. Not for gold, which follows its price. */
final class ValueHolding
{
    public function __construct(private readonly WorkspaceContext $context, private readonly ExchangeRates $rates, private readonly ActivityLogger $activity) {}

    /**
     * @param  string|null  $on  Y-m-d, null for today
     */
    public function handle(Holding $holding, Money $amount, ?string $on = null): HoldingValuation
    {
        return DB::transaction(function () use ($holding, $amount, $on): HoldingValuation {
            $holding = Holding::query()->visibleTo((string) $this->context->userId())->lock('for no key update')->findOrFail($holding->id);
            $today = $this->rates->today();
            $on ??= min($today, $holding->ended_on ?? $today);
            $problem = match (true) {
                $holding->isGold() => throw Refused::conflict('holding_follows_price'),
                $amount->currency !== $holding->currency => ['amount', 'other_currency', ['currency' => $holding->currency]],
                $on > $today => ['valued_on', 'day_to_come'],
                $holding->purchased_on !== null && $on < $holding->purchased_on => ['valued_on', 'before_the_purchase'],
                $holding->ended_on !== null && $on > $holding->ended_on => ['valued_on', 'after_the_end'],
                default => null,
            };
            if ($problem !== null) {
                throw Refused::field(...$problem);
            }

            $valuation = $holding->valuations()->firstOrNew(['valued_on' => $on]);
            $valuation->amount = $amount->amount;
            if ($valuation->isDirty()) {
                $changes = ['valued_on' => $on, 'amount' => ['old' => $valuation->getRawOriginal('amount'), 'new' => $amount->amount]];
                $valuation->save();
                $this->activity->record('holding.valued', $holding, $changes);
            }

            return $valuation;
        });
    }
}
