<?php

namespace App\Modules\Holdings\Http\Controllers;

use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Holdings\Actions\OverrideMetalPrice;
use App\Modules\Holdings\Http\Requests\MetalPricesRequest;
use App\Modules\Holdings\Http\Requests\OverrideMetalPriceRequest;
use App\Modules\Holdings\Models\Holding;
use App\Modules\Holdings\Models\MetalPrice;
use App\Modules\Holdings\Support\GramPrice;
use App\Modules\Holdings\Support\MetalPrices;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

final class MetalPriceController
{
    public function __construct(private readonly MetalPrices $prices, private readonly ExchangeRates $rates) {}

    public function index(MetalPricesRequest $request): JsonResponse
    {
        Gate::authorize('viewAny', Holding::class);
        $day = $request->day($this->rates);
        $lines = [...array_map(fn (int $karat): array => [MetalPrice::GOLD, $karat], MetalPrice::KARATS), [MetalPrice::SILVER, MetalPrice::PURE]];
        $prices = $this->prices->on(array_map(fn (array $line): array => [...$line, $day], $lines));

        return new JsonResponse(['data' => array_map(fn (array $line): array => self::line($line[0], $line[1], $prices[$line[0]][$line[1]][$day] ?? null, $request->grams()), $lines)]);
    }

    public function override(OverrideMetalPriceRequest $request, OverrideMetalPrice $override): JsonResponse
    {
        Gate::authorize('manage', Holding::class);
        ['metal' => $metal, 'karat' => $karat] = $request->validated();
        $day = $request->validated('price_on') ?? $this->rates->today();
        $override->handle($metal, $karat, $day, $request->price());

        return new JsonResponse(['data' => self::line($metal, $karat, $this->prices->find($metal, $karat, $day), null)]);
    }

    /**
     * @param  numeric-string|null  $grams
     * @return array<string, mixed>
     */
    private static function line(string $metal, int $karat, ?GramPrice $price, ?string $grams): array
    {
        return [
            'metal' => $metal, 'karat' => $karat, 'price_per_gram' => $price?->price, 'price_on' => $price?->on, 'source' => $price?->source,
            'worth' => $grams === null ? null : $price?->of($grams),
        ];
    }
}
