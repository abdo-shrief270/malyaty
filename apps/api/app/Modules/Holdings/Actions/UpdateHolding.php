<?php

namespace App\Modules\Holdings\Actions;

use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Holdings\Models\Holding;
use App\Modules\Holdings\Support\HoldingInput;
use App\Modules\Holdings\Support\PayoutPlan;
use App\Modules\Holdings\Support\Refused;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Reports\Actions\WithdrawExports;
use Illuminate\Support\Facades\DB;

/**
 * Changes a holding, archives it and brings it back, hides it from the others or shares it with them, and its planned payouts with it.
 * Whether the member may do that is asked before (Policies\HoldingPolicy: `update`, and `changeVisibility` for hiding and sharing).
 *
 * @phpstan-import-type HoldingData from HoldingInput
 */
final class UpdateHolding
{
    public function __construct(
        private readonly WorkspaceContext $context,
        private readonly ExchangeRates $rates,
        private readonly HoldingInput $input,
        private readonly PayoutPlan $payouts,
        private readonly WithdrawExports $files,
        private readonly ActivityLogger $activity,
    ) {}

    /**
     * @param  HoldingData  $data  only what changes
     */
    public function handle(Holding $holding, array $data): Holding
    {
        return DB::transaction(function () use ($holding, $data): Holding {
            // Read again as the acting member: its owner may have made it private a moment ago.
            $holding = Holding::query()->visibleTo((string) $this->context->userId())->lock('for no key update')->findOrFail($holding->id);
            $before = clone $holding;
            $visibility = $data['visibility'] ?? $holding->visibility;
            $holding->fill(['visibility' => $visibility, 'owner_user_id' => $visibility === Holding::VISIBILITY_PRIVATE ? $holding->owner_user_id ?? $this->context->userId() : null]);
            $holding->ended_on = $this->endOf($holding, $data);
            $this->input->give($holding, $data);

            $isChanged = $holding->isDirty();
            $this->log($holding);
            $holding->save();
            if ($holding->isPrivate() && ! $before->isPrivate()) {
                // It is in their net worth of every month.
                $this->files->handle((string) $holding->owner_user_id, 'net_worth');
            }
            if ($isChanged || isset($data['plan_payouts'])) {
                $this->payouts->follow($holding, $data['plan_payouts'] ?? null, $before);
            }

            return $holding;
        });
    }

    /**
     * @param  HoldingData  $data
     */
    private function endOf(Holding $holding, array $data): ?string
    {
        if (! ($data['is_archived'] ?? $holding->isArchived())) {
            return isset($data['ended_on']) ? throw Refused::field('ended_on', 'not_archived') : null;
        }

        return $data['ended_on'] ?? $holding->ended_on ?? $this->rates->today();
    }

    /**
     * An entry is for everybody or for the owner, as the holding is when it is written. So what else changes while it is hidden or shared is
     * written down as private: nobody else reads in the log what it was called then.
     */
    private function log(Holding $holding): void
    {
        $changes = ActivityLogger::changes($holding);
        $visibility = $changes['visibility'] ?? null;
        unset($changes['visibility'], $changes['owner_user_id']);
        if ($visibility !== null) {
            $this->activity->record('holding.visibility_changed', $holding, ['visibility' => $visibility]);
        }
        if ($changes !== []) {
            $subject = $visibility === null ? $holding : (clone $holding)->forceFill([
                'visibility' => Holding::VISIBILITY_PRIVATE,
                'owner_user_id' => $holding->owner_user_id ?? $holding->getRawOriginal('owner_user_id'),
            ]);
            $this->activity->record('holding.updated', $subject, $changes);
        }
    }
}
