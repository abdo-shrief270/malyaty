<?php

namespace App\Modules\Holdings\Actions;

use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Holdings\Models\Holding;
use App\Modules\Holdings\Support\HoldingInput;
use App\Modules\Holdings\Support\PayoutPlan;
use App\Modules\Holdings\Support\Refused;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Support\Facades\DB;

/**
 * Writes down something that is owned. It records no transaction: what was paid for it is one of its own, if anybody wants it.
 *
 * @phpstan-import-type HoldingData from HoldingInput
 */
final class CreateHolding
{
    /** That one member added. For all together it would tell how many private ones there are. */
    public const int MAX_HOLDINGS = 500;

    public function __construct(
        private readonly WorkspaceContext $context,
        private readonly ExchangeRates $rates,
        private readonly HoldingInput $input,
        private readonly PayoutPlan $payouts,
        private readonly ActivityLogger $activity,
    ) {}

    /**
     * @param  HoldingData  $data  with `type` and `name`
     */
    public function handle(array $data): Holding
    {
        return DB::transaction(function () use ($data): Holding {
            $userId = $this->context->userId();
            if (Holding::query()->where('created_by', $userId)->count() >= self::MAX_HOLDINGS) {
                throw Refused::conflict('holdings_limit_reached');
            }
            $base = $this->context->requireWorkspace()->baseCurrency();
            $visibility = $data['visibility'] ?? Holding::VISIBILITY_WORKSPACE;
            $holding = new Holding(['type' => $data['type'] ?? null, 'created_by' => $userId, 'visibility' => $visibility, 'owner_user_id' => $visibility === Holding::VISIBILITY_PRIVATE ? $userId : null]);
            $holding->fill([
                // The price of gold is in the currency of the workspace.
                'currency' => $holding->isGold() ? $base : ($data['worth'] ?? $data['purchase_amount'] ?? null)->currency ?? $base,
                'is_zakatable' => $holding->isGold() || $holding->isSavings(),
            ]);
            $this->input->give($holding, $data);
            $holding->save();
            if (isset($data['worth'])) {
                $holding->valuations()->create(['valued_on' => $this->rates->today(), 'amount' => $data['worth']->amount]);
            }
            $this->activity->record('holding.created', $holding, [
                ...array_filter($holding->only(['type', 'name', 'currency', 'grams', 'karat', 'purchase_amount', 'purchased_on', 'matures_on']), fn (mixed $value): bool => $value !== null),
                ...isset($data['worth']) ? ['worth' => $data['worth']->amount] : [],
            ]);
            $this->payouts->follow($holding, $data['plan_payouts'] ?? true);

            return $holding;
        });
    }
}
