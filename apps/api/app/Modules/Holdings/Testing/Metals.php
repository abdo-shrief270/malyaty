<?php

namespace App\Modules\Holdings\Testing;

use App\Modules\Holdings\Actions\OverrideMetalPrice;
use App\Modules\Holdings\Actions\UpdateMetalPrices;
use App\Modules\Holdings\Feeds\MetalFeed;
use App\Modules\Holdings\Feeds\OuncePrice;
use App\Modules\Holdings\Models\MetalPrice;
use App\Modules\Kernel\Money\Money;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Testing\Tenants;

/**
 * Test helpers for what depends on the price of gold or silver: a test database has none until a test puts it there.
 *
 *     Metals::feed('2026-10-01', gold: '2650.40', silver: '31.20');     // dollars an ounce, for everybody
 *     Metals::own($workspace, '2026-10-01', 620000);                    // a gram of 21 karat gold, in the workspace
 */
final class Metals
{
    public static function feed(string $on, string $gold, ?string $silver = null): void
    {
        $rows = [new OuncePrice($on, MetalPrice::GOLD, MetalPrice::FEED_CURRENCY, $gold), ...$silver === null ? [] : [new OuncePrice($on, MetalPrice::SILVER, MetalPrice::FEED_CURRENCY, $silver)]];

        app(UpdateMetalPrices::class, ['feed' => new class($rows) implements MetalFeed
        {
            /** @param  list<OuncePrice>  $rows */
            public function __construct(private readonly array $rows) {}

            public function name(): string
            {
                return 'test';
            }

            public function prices(?string $from = null, ?string $to = null): array
            {
                return $this->rows;
            }
        }])->handle($on);
    }

    /**
     * @param  int  $price  of a gram, in minor units of the workspace's currency
     */
    public static function own(Workspace $workspace, string $on, int $price, int $karat = 21, string $metal = MetalPrice::GOLD): void
    {
        Tenants::within($workspace, fn () => app(OverrideMetalPrice::class)->handle($metal, $karat, $on, Money::of($price, $workspace->base_currency)), as: $workspace->owner);
    }
}
