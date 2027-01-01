<?php

namespace App\Modules\Scheduled\Http\Resources;

use App\Modules\Kernel\Money\Money;
use App\Modules\Scheduled\Models\ScheduledItem;
use App\Modules\Scheduled\Support\Plan;

/** `SchedulePlanPreview` in the contract, of an item that is not stored. */
final class PlanPreview
{
    private const int SHOWN = 60;

    /**
     * @return array<string, mixed>
     */
    public static function of(ScheduledItem $item): array
    {
        $money = fn (int $amount): Money => Money::of($amount, $item->currency);
        $payments = Plan::payments($item);
        // Without the pot of a gam'eya.
        $paid = array_filter($payments, fn (array $one): bool => $one['principal'] !== null);

        return [
            'amount' => $item->amount,
            'total' => $money(array_sum(array_column($paid, 'amount'))),
            'total_interest' => $money((int) array_sum(array_column($paid, 'interest'))),
            'payout' => count($paid) < count($payments) ? $item->total : null,
            'payments' => array_map(fn (array $one): array => [
                ...$one,
                'amount' => $money($one['amount']),
                'principal' => $one['principal'] === null ? null : $money($one['principal']),
                'interest' => $one['interest'] === null ? null : $money($one['interest']),
            ], array_slice($payments, 0, self::SHOWN)),
        ];
    }
}
