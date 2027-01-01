<?php

namespace App\Modules\Zakat\Support;

use App\Modules\Holdings\Models\MetalPrice;
use App\Modules\Holdings\Support\MetalPrices;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Zakat\Models\ZakatProfile;

/** Works out the zakat of the acting member as it would be today, by the rules in the contract. It stores nothing. */
final class Estimator
{
    /** What the nisab is the price of: a metal, its karat and how many grams. */
    public const array NISAB = [ZakatProfile::GOLD => [MetalPrice::GOLD, 21, 85], ZakatProfile::SILVER => [MetalPrice::SILVER, MetalPrice::PURE, 595]];

    public function __construct(private readonly WorkspaceContext $context, private readonly Wealth $wealth, private readonly MetalPrices $prices) {}

    /** That of the acting member, or an unsaved one with the defaults. */
    public function profile(): ZakatProfile
    {
        return ZakatProfile::query()->of($this->context->userId())->first() ?? new ZakatProfile(['owner_user_id' => $this->context->userId()]);
    }

    public function of(ZakatProfile $profile): Estimate
    {
        $items = array_filter($this->wealth->of($profile), fn (Item $item): bool => $item->counts && ! $item->amount?->isZero());
        $counted = Group::of(array_values(array_filter($items, fn (Item $item): bool => ! $item->isDeducted)));
        $deducted = Group::of(array_values(array_filter($items, fn (Item $item): bool => $item->isDeducted)));
        $sum = fn (array $groups): int => array_sum(array_map(fn (Group $group): int => $group->amount->amount, $groups));
        $missing = array_unique(array_map(fn (Item $item): string => $item->currency, array_filter($items, fn (Item $item): bool => $item->amount === null && $item->hasPrice)));
        sort($missing);

        [$metal, $karat, $grams] = self::NISAB[$profile->nisab_basis];
        $price = $this->prices->find($metal, $karat);

        return new Estimate(
            $profile, $counted, $deducted,
            Money::of(max($sum($counted) - $sum($deducted), 0), $this->context->requireWorkspace()->baseCurrency()),
            $price, $price?->of((string) $grams), $missing,
            array_values(array_filter($items, fn (Item $item): bool => ! $item->hasPrice)),
        );
    }
}
