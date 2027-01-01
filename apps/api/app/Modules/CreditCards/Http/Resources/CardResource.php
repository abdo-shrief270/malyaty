<?php

namespace App\Modules\CreditCards\Http\Resources;

use App\Modules\CreditCards\Models\CreditCard;
use App\Modules\CreditCards\Support\CardState;
use App\Modules\CreditCards\Support\Cashback;
use App\Modules\CreditCards\Support\Percent;
use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Transactions\Models\Transaction;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;

/**
 * `Card` in the contract, for a member who sees the account.
 *
 * @property CardState $resource
 */
final class CardResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $card = $this->resource;
        $account = $card->account;
        $toPay = $card->toPay();
        $mayRecord = ! $account->is_archived && Gate::allows('create', Transaction::class);

        return [
            'account' => $account->only(['id', 'name', 'institution', 'last_four', 'currency', 'visibility', 'is_archived']),
            'settings' => $card->settings === null ? null : self::settings($card->settings),
            'used' => $card->used(),
            'kept' => $card->kept(),
            'available' => $card->available(),
            'to_pay' => $toPay === null ? null : [
                'statement_id' => $toPay->statement->id,
                'amount' => $card->money($toPay->left),
                'minimum' => $card->money(max($toPay->minimum - $toPay->paid, 0)),
                'due_on' => $toPay->statement->due_on,
                'days_left' => (int) CarbonImmutable::parse(app(ExchangeRates::class)->today(), 'UTC')->diffInDays(CarbonImmutable::parse($toPay->statement->due_on, 'UTC')),
            ],
            'overdue' => $card->overdue(),
            'open_period' => $card->settings === null ? null : [
                'from' => $card->openFrom,
                'closes_on' => $card->closesOn,
                'spent' => $card->spent(),
                'estimated_cashback' => app(Cashback::class)->estimate($card),
            ],
            'can' => [
                'update' => Gate::allows('change', [CreditCard::class, $account]),
                'pay' => $mayRecord,
                'buy' => $mayRecord,
                'record_fee' => $mayRecord,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function settings(CreditCard $card): array
    {
        return [
            ...$card->only(['limit', 'statement_day', 'due_day']),
            'min_payment_percent' => Percent::text($card->min_payment_percent),
            'monthly_interest_rate' => Percent::text($card->monthly_interest_rate),
            ...$card->only(['annual_fee', 'annual_fee_month', 'late_fee']),
            'cash_advance_fee_percent' => Percent::text($card->cash_advance_fee_percent),
            'reward_type' => $card->reward_type,
            'reward_rate' => Percent::text($card->reward_rate),
        ];
    }
}
