<?php

namespace App\Modules\Scheduled\Http\Resources;

use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Scheduled\Models\ScheduledOccurrence;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;

/**
 * `ScheduledOccurrence` in the contract, for a member who sees the item. The transaction can be in an account they do not see:
 * then they learn that there is one and nothing about it. Load RELATIONS first.
 *
 * @mixin ScheduledOccurrence
 */
final class ScheduledOccurrenceResource extends JsonResource
{
    public const array RELATIONS = ['item.account', 'transaction'];

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $isHidden = $this->transaction !== null && Gate::denies('view', $this->transaction);

        return [
            'id' => $this->id,
            'item' => [
                ...$this->item->only(['id', 'kind', 'direction', 'title', 'posting_mode']),
                'amount_is_estimate' => $this->item->isEstimate(),
                'account' => ['id' => $this->item->account->id, 'name' => $this->item->account->name, 'type' => $this->item->account->type],
            ],
            'due_on' => $this->due_on,
            'direction' => $this->direction,
            'amount' => $this->amount,
            'principal' => $this->principal,
            'interest' => $this->interest,
            'status' => $this->stateOn(app(ExchangeRates::class)->today()),
            'settled_early' => $this->settled_with_id !== null,
            'problem' => $this->problem,
            'transaction' => $this->transaction === null || $isHidden ? null : [
                ...$this->transaction->only(['id', 'status', 'account_id', 'amount', 'occurred_on']),
            ],
            'transaction_is_hidden' => $isHidden,
            'can' => [
                'confirm' => $this->isOpen() && ! $isHidden && Gate::allows('confirm', $this->resource),
                'skip' => $this->isOpen() && ! $isHidden && Gate::allows('skip', $this->resource),
                'reopen' => $this->status === ScheduledOccurrence::SKIPPED && $this->settled_with_id === null && Gate::allows('reopen', $this->resource),
            ],
        ];
    }
}
