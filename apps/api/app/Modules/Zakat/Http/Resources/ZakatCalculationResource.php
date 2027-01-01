<?php

namespace App\Modules\Zakat\Http\Resources;

use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Zakat\Models\ZakatCalculation;
use App\Modules\Zakat\Models\ZakatPayment;
use App\Modules\Zakat\Support\HijriDate;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * `ZakatCalculation` in the contract. Build it from load().
 *
 * @mixin ZakatCalculation
 */
final class ZakatCalculationResource extends JsonResource
{
    /**
     * @param  Builder<ZakatCalculation>  $calculations
     * @return Builder<ZakatCalculation>
     */
    public static function load(Builder $calculations): Builder
    {
        return $calculations->with('payments.transaction.account');
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $calculation = $this->resource;
        $left = $calculation->left();
        $lines = fn (array $lines): array => array_map(fn (array $line): array => [...$line, 'amount' => $calculation->money($line['amount'])], $lines);

        return [
            'id' => $this->id,
            'is_estimate' => true,
            'calculated_on' => $this->calculated_on,
            'due_on' => $this->due_on,
            'calendar' => $this->calendar,
            'due_on_hijri' => HijriDate::of($this->due_on),
            'nisab_basis' => $this->nisab_basis,
            'nisab' => $calculation->money($this->nisab_amount),
            'zakatable' => $calculation->money($this->zakatable_amount),
            'due' => $calculation->money($this->due_amount),
            'paid' => $calculation->paid(),
            'waiting' => $calculation->waiting(),
            'left' => $left,
            'is_paid' => $this->due_amount > 0 && $left->isZero(),
            'counted' => $lines($this->breakdown['counted']),
            'deducted' => $lines($this->breakdown['deducted']),
            'payments' => $calculation->payments->filter(fn (ZakatPayment $payment): bool => $payment->stands())
                ->sortBy([fn (ZakatPayment $a, ZakatPayment $b): int => [$b->transaction->occurred_on, $b->id] <=> [$a->transaction->occurred_on, $a->id]])
                ->map(fn (ZakatPayment $payment): array => self::payment($payment, $calculation))->values()->all(),
            'created_at' => $this->created_at->toIso8601ZuluString(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function payment(ZakatPayment $payment, ZakatCalculation $calculation): array
    {
        $transaction = $payment->transaction;
        // Its account can be somebody's private one by now.
        $isSeen = $transaction->isVisibleTo((string) app(WorkspaceContext::class)->userId());

        return [
            'id' => $payment->id,
            'amount' => $transaction->amount,
            'base' => $calculation->money($transaction->base_amount),
            'paid_on' => $transaction->occurred_on,
            'counts' => $payment->counts(),
            'account' => $isSeen ? $transaction->account->only(['id', 'name']) : null,
            'transaction_id' => $isSeen ? $transaction->id : null,
        ];
    }
}
