<?php

namespace App\Modules\Holdings\Actions;

use App\Modules\Currency\Support\Currencies;
use App\Modules\Holdings\Models\MetalPrice;
use App\Modules\Kernel\Activity\ActivityLogger;
use App\Modules\Kernel\Money\Money;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Support\Facades\DB;

/** The workspace's own price of a gram on a day, or none any more. It is for everybody in it, and so is the entry in the log. */
final class OverrideMetalPrice
{
    public function __construct(private readonly WorkspaceContext $context, private readonly Currencies $currencies, private readonly ActivityLogger $activity) {}

    /**
     * @param  Money|null  $price  of a gram, in the base currency; null takes it away
     */
    public function handle(string $metal, int $karat, string $on, ?Money $price): void
    {
        DB::transaction(function () use ($metal, $karat, $on, $price): void {
            // There may be no row yet to lock, so two changes of the same price take turns on its name.
            $name = implode('|', ['metal_prices', $this->context->requireId('Setting the price of gold'), $on, $metal, $karat]);
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', [$name]);

            $own = MetalPrice::query()->firstOrNew(['price_on' => $on, 'metal' => $metal, 'karat' => $karat, 'currency' => $this->context->requireWorkspace()->baseCurrency()]);
            if ($price === null) {
                if ($own->exists) {
                    $own->delete();
                    $this->activity->record('metal_price.override_removed', $own, $own->only(['price_on', 'metal', 'karat', 'currency', 'price_per_gram']));
                }

                return;
            }
            $units = $this->currencies->minorUnit($price->currency);
            $own->price_per_gram = bcdiv((string) $price->amount, bcpow('10', (string) $units), 8);
            if ($own->isDirty()) {
                $changes = [...$own->only(['price_on', 'metal', 'karat', 'currency']), 'price_per_gram' => ['old' => $own->getRawOriginal('price_per_gram'), 'new' => $own->price_per_gram]];
                $own->save();
                $this->activity->record('metal_price.overridden', $own, $changes);
            }
        });
    }
}
