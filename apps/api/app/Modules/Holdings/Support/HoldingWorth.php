<?php

namespace App\Modules\Holdings\Support;

use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Currency\Support\Rate;
use App\Modules\Holdings\Models\Holding;
use App\Modules\Holdings\Models\HoldingValuation;
use App\Modules\Holdings\Models\MetalPrice;
use App\Modules\Kernel\Http\Errors\ApiException;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use App\Modules\Reports\Support\RatesOfDays;
use Illuminate\Support\Collection;

/**
 * What holdings were worth on a day, by the rules in the contract (holdings.yaml, "What it is worth"). Nothing of it is stored, so a
 * price or an estimate that comes late is right at once. It does not ask who may see them.
 */
final class HoldingWorth
{
    public function __construct(
        private readonly WorkspaceContext $context,
        private readonly ExchangeRates $exchange,
        private readonly RatesOfDays $rates,
        private readonly MetalPrices $prices,
    ) {}

    /**
     * @param  iterable<Holding>  $holdings
     * @param  list<string>  $days
     * @return array<string, array<string, Worth>> by holding and day, for the days it was owned
     */
    public function on(iterable $holdings, array $days): array
    {
        $wanted = [];
        foreach ($holdings as $holding) {
            foreach ($days as $day) {
                if ($holding->countsOn($day)) {
                    $wanted[] = [$holding, $day];
                }
            }
        }

        return $this->of($wanted);
    }

    /**
     * Tells each what it is worth today, or was on its last day, also in the currency of the workspace.
     *
     * @param  iterable<Holding>  $holdings
     */
    public function give(iterable $holdings): void
    {
        $today = $this->exchange->today();
        $wanted = [];
        foreach ($holdings as $holding) {
            $wanted[] = [$holding, $holding->ended_on ?? $today];
        }
        $worth = $this->of($wanted);
        $base = $this->context->requireWorkspace()->baseCurrency();
        $rates = $this->rates->in($base, array_map(fn (array $one): array => [$one[0]->currency, $one[1]], $wanted));
        foreach ($wanted as [$holding, $day]) {
            $is = $worth[$holding->id][$day];
            $holding->worth = new Worth($is->amount, $is->basis, $is->on, $is->perGram, self::converted($is->amount, $rates[$holding->currency][$day] ?? null));
        }
    }

    public static function converted(?Money $amount, ?Rate $rate): ?Money
    {
        try {
            return $amount === null ? null : $rate?->convert($amount);
        } catch (ApiException) {
            return null;
        }
    }

    /**
     * @param  list<array{Holding, string}>  $wanted
     * @return array<string, array<string, Worth>>
     */
    private function of(array $wanted): array
    {
        $ofGold = [];
        foreach ($wanted as [$holding, $day]) {
            if ($holding->isGold()) {
                $ofGold[$holding->karat.$day] = [MetalPrice::GOLD, (int) $holding->karat, $day];
            }
        }
        $prices = $this->prices->on(array_values($ofGold));
        $estimates = $this->estimates(collect($wanted)->map(fn (array $one): Holding => $one[0])->reject->isGold());

        $worth = [];
        foreach ($wanted as [$holding, $day]) {
            $worth[$holding->id][$day] = $holding->isGold()
                ? self::ofGold($holding, $prices[MetalPrice::GOLD][(int) $holding->karat][$day] ?? null)
                : self::estimated($holding, $day, $estimates[$holding->id] ?? []);
        }

        return $worth;
    }

    private static function ofGold(Holding $holding, ?GramPrice $price): Worth
    {
        /** @var numeric-string $grams */
        $grams = (string) $holding->grams;

        return new Worth($price?->of($grams), Worth::PRICE, $price?->on, $price?->price);
    }

    /**
     * @param  list<HoldingValuation>  $estimates  the latest day first
     */
    private static function estimated(Holding $holding, string $day, array $estimates): Worth
    {
        $latest = array_find($estimates, fn (HoldingValuation $estimate): bool => $estimate->valued_on <= $day);
        $isBought = $holding->purchase_amount !== null && ($holding->isSavings() || ($holding->purchased_on !== null && $holding->purchased_on <= $day));
        if ($latest === null && $isBought) {
            return new Worth($holding->purchase(), Worth::PURCHASE, $holding->purchased_on);
        }
        $estimate = $latest ?? array_last($estimates);

        return new Worth($estimate === null ? null : Money::of($estimate->amount, $holding->currency), Worth::ESTIMATE, $estimate?->valued_on);
    }

    /**
     * @param  Collection<int, Holding>  $holdings
     * @return array<string, list<HoldingValuation>>
     */
    private function estimates(Collection $holdings): array
    {
        $estimates = [];
        foreach (HoldingValuation::query()->whereIn('holding_id', $holdings->pluck('id')->unique())->orderByDesc('valued_on')->get() as $estimate) {
            $estimates[$estimate->holding_id][] = $estimate;
        }

        return $estimates;
    }
}
