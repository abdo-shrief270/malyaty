<?php

namespace App\Modules\CostCenters\Support;

/**
 * What a car burns, from its fuel logs. It can only be known between two full tanks: what went in after the first, up to and
 * with the second, is what was burnt on the way between them. Both ends need an odometer; a fill without one, or that did not
 * fill the tank, is added to the stretch it is in.
 *
 * Exact: litres are counted in hundredths, money in minor units, and only the two answers are rounded.
 *
 * @phpstan-type Fill array{day: string, odometer: int|null, litres: numeric-string, is_full: bool, cost: numeric-string|null}
 */
final readonly class FuelUse
{
    public const string TOO_FEW_FULL_TANKS = 'too_few_full_tanks';

    public const string NO_DISTANCE = 'no_distance';

    public const string NO_FUEL_MONEY = 'no_fuel_money';

    /**
     * @param  int  $stretches  how many there are
     * @param  int  $distance  of all of them
     * @param  numeric-string  $centilitres  of all of them
     * @param  int  $paidDistance  of those of which the cost of every fill is known
     * @param  numeric-string  $cost  of these, in minor units
     */
    private function __construct(private int $stretches, public int $distance, private string $centilitres, private int $paidDistance, private string $cost) {}

    /**
     * @param  iterable<Fill>  $fills  in the order they were made; `cost` is null when it is not known
     * @param  string  $from  a stretch counts when it ends on this day or later
     */
    public static function of(iterable $fills, string $from): self
    {
        $start = null;
        $centilitres = $cost = '0';
        $isPaid = true;
        [$stretches, $distance, $allCentilitres, $paidDistance, $allCost] = [0, 0, '0', 0, '0'];
        foreach ($fills as $fill) {
            $centilitres = bcadd($centilitres, bcmul($fill['litres'], '100', 0), 0);
            $cost = bcadd($cost, $fill['cost'] ?? '0', 0);
            $isPaid = $isPaid && $fill['cost'] !== null;
            if (! $fill['is_full'] || $fill['odometer'] === null) {
                continue;
            }
            if ($start !== null && $fill['day'] >= $from) {
                $stretches++;
                $distance += $fill['odometer'] - $start;
                $allCentilitres = bcadd($allCentilitres, $centilitres, 0);
                if ($isPaid) {
                    $paidDistance += $fill['odometer'] - $start;
                    $allCost = bcadd($allCost, $cost, 0);
                }
            }
            $start = $fill['odometer'];
            $centilitres = $cost = '0';
            $isPaid = true;
        }

        return new self($stretches, $distance, $allCentilitres, $paidDistance, $allCost);
    }

    /** Why there is no consumption, or null. */
    public function missing(): ?string
    {
        return match (true) {
            $this->stretches === 0 => self::TOO_FEW_FULL_TANKS,
            $this->distance === 0 => self::NO_DISTANCE,
            default => null,
        };
    }

    /** Why there is no cost of a kilometre, or null. */
    public function costMissing(): ?string
    {
        return $this->missing() ?? ($this->paidDistance === 0 ? self::NO_FUEL_MONEY : null);
    }

    /** Litres for 100 km, with one decimal. */
    public function per100Km(): ?string
    {
        // Hundredths of a litre for one kilometre are litres for a hundred.
        return $this->missing() !== null ? null : bcround(bcdiv($this->centilitres, (string) $this->distance, 10), 1);
    }

    /**
     * Of one kilometre, in minor units.
     *
     * @return numeric-string|null
     */
    public function costPerKm(): ?string
    {
        return $this->costMissing() !== null ? null : bcround(bcdiv($this->cost, (string) $this->paidDistance, 10), 0);
    }
}
