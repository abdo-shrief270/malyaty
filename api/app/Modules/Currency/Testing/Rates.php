<?php

namespace App\Modules\Currency\Testing;

use App\Modules\Currency\Actions\SetRateOverride;
use App\Modules\Currency\Actions\UpdateExchangeRates;
use App\Modules\Currency\Feeds\FeedRate;
use App\Modules\Currency\Feeds\RateFeed;
use App\Modules\Currency\Support\RateNumber;
use App\Modules\Tenancy\Models\Workspace;
use App\Modules\Tenancy\Testing\Tenants;
use InvalidArgumentException;

/**
 * Test helpers for every module that converts money: a test database has no rates until a test puts them there.
 *
 *     Rates::feed('2026-03-31', ['EGP' => '54.23', 'EUR' => '0.92']);           // one USD in each, for everybody
 *     Rates::override($workspace, '2026-03-31', 'USD', 'EGP', '60');            // the workspace's own rate
 */
final class Rates
{
    /**
     * Stores rows of the feed for a day, the way the daily job does.
     *
     * @param  array<string, string>  $perUsd  how much of each currency one USD buys
     */
    public static function feed(string $on, array $perUsd): void
    {
        $rows = [];
        foreach ($perUsd as $currency => $rate) {
            $rows[] = new FeedRate($on, 'USD', $currency, $rate);
        }

        app(UpdateExchangeRates::class, ['feed' => new class($rows) implements RateFeed
        {
            /** @param  list<FeedRate>  $rows */
            public function __construct(private readonly array $rows) {}

            public function name(): string
            {
                return 'test';
            }

            public function rates(string $base, ?string $on = null): array
            {
                return $this->rows;
            }

            public function between(string $base, string $from, string $to): array
            {
                return $this->rows;
            }
        }])->handle($on);
    }

    public static function override(Workspace $workspace, string $on, string $base, string $quote, string $rate): void
    {
        $number = RateNumber::normalise($rate) ?? throw new InvalidArgumentException("[{$rate}] is not a usable exchange rate.");

        Tenants::within($workspace, fn () => app(SetRateOverride::class)->handle($on, $base, $quote, $number), $workspace->owner);
    }
}
