<?php

namespace App\Modules\Holdings\Actions;

use App\Modules\Currency\Feeds\RateFeedUnavailable;
use App\Modules\Currency\Support\RateNumber;
use App\Modules\Holdings\Feeds\MetalFeed;
use App\Modules\Holdings\Feeds\OuncePrice;
use App\Modules\Holdings\Models\MetalPrice;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Fetches what an ounce of gold and silver costs into the global rows of `metal_prices`, as the price of a pure gram in dollars. Rows that
 * cannot be used are left out and logged, and a day that is fetched again is updated. Not in the activity log: this belongs to no workspace.
 */
final class UpdateMetalPrices
{
    /** Grams in a troy ounce. */
    public const string OUNCE = '31.1034768';

    public function __construct(private readonly MetalFeed $feed, private readonly WorkspaceContext $context) {}

    /**
     * @param  string|null  $from  YYYY-MM-DD, the first of some days that were missed (a month at most); null for the latest prices
     * @param  string|null  $to  the last one, or the same
     * @return int how many prices were stored
     *
     * @throws RateFeedUnavailable
     */
    public function handle(?string $from = null, ?string $to = null): int
    {
        // Without a day, the latest may already be tomorrow's date where the source is.
        $latest = $to ?? $from ?? Carbon::now('UTC')->addDay()->toDateString();
        $rows = $this->feed->prices($from, $to);
        $prices = $left = [];
        foreach ($rows as $row) {
            $gram = self::gram($row, $latest);
            if ($gram === null) {
                $left[] = mb_substr("{$row->date} {$row->metal} {$row->price}", 0, 80);
            } else {
                // In one order, so two runs at once do not deadlock.
                $prices[$row->metal.$row->date] = ['price_on' => $row->date, 'metal' => $row->metal, 'price_per_gram' => $gram];
            }
        }
        ksort($prices);
        if ($left !== []) {
            Log::warning('Metal price feed: rows were left out.', ['feed' => $this->feed->name(), 'rows' => array_slice($left, 0, 20), 'count' => count($left)]);
        }
        if ($prices === [] && ($from === null || $left !== [])) {
            throw new RateFeedUnavailable("The metal price feed [{$this->feed->name()}] gave no usable price.");
        }
        $missing = array_diff(MetalPrice::METALS, array_column($prices, 'metal'));
        if ($from === null && $missing !== []) {
            Log::warning('Metal price feed: a metal is missing, its old price is still used.', ['feed' => $this->feed->name(), 'metals' => array_values($missing)]);
        }
        $this->store(array_values($prices));

        return count($prices);
    }

    /** @return numeric-string|null */
    private static function gram(OuncePrice $row, string $latest): ?string
    {
        $ounce = RateNumber::normalise($row->price);
        $isUsable = $ounce !== null && in_array($row->metal, MetalPrice::METALS, true) && $row->currency === MetalPrice::FEED_CURRENCY
            && preg_match('/^(\d{4})-(\d{2})-(\d{2})\z/', $row->date, $date) === 1 && checkdate((int) $date[2], (int) $date[3], (int) $date[1]) && $row->date <= $latest;
        if (! $isUsable) {
            return null;
        }
        $gram = bcround(bcdiv($ounce, self::OUNCE, 20), 8);

        return bccomp($gram, '0', 8) > 0 ? $gram : null;
    }

    /**
     * @param  list<array{price_on: string, metal: string, price_per_gram: string}>  $prices
     */
    private function store(array $prices): void
    {
        $now = now();
        $rows = array_map(fn (array $price): array => [
            'id' => Str::lower((string) Str::ulid()), 'workspace_id' => null, 'karat' => MetalPrice::PURE, 'currency' => MetalPrice::FEED_CURRENCY,
            'source' => $this->feed->name(), 'created_at' => $now, 'updated_at' => $now, ...$price,
        ], $prices);

        // Rows without a workspace can be written only with tenancy off (the policies of the table), as with the exchange rates.
        $this->context->withoutTenancy(fn () => DB::transaction(fn () => DB::table('metal_prices')
            ->upsert($rows, ['workspace_id', 'price_on', 'metal', 'karat', 'currency'], ['price_per_gram', 'source', 'updated_at'])));
    }
}
