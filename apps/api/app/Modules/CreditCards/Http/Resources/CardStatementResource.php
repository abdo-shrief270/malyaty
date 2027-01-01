<?php

namespace App\Modules\CreditCards\Http\Resources;

use App\Modules\CreditCards\Models\CardStatement;
use App\Modules\CreditCards\Support\CardLedger;
use App\Modules\CreditCards\Support\StatementState;
use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Kernel\Money\Money;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * `CardStatement` in the contract. The request has the ledger of the card (LEDGER), which all of them are read from.
 *
 * @mixin CardStatement
 */
final class CardStatementResource extends JsonResource
{
    public const string LEDGER = 'credit_cards.ledger';

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var CardLedger $ledger */
        $ledger = $request->attributes->get(self::LEDGER);
        $state = new StatementState($this->resource, $ledger, app(ExchangeRates::class)->today());
        $money = fn (int $amount): Money => Money::of($amount, $this->currency);

        return [
            ...$this->resource->only(['id', 'period_start_on', 'period_end_on', 'due_on']),
            'balance' => $money($state->balance),
            'minimum' => $money($state->minimum),
            'paid' => $money($state->paid),
            'left' => $money($state->left),
            'status' => $state->status(),
            'paid_on' => $state->paidOn(),
        ];
    }
}
