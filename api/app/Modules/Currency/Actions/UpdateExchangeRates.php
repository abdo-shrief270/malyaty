<?php

namespace App\Modules\Currency\Actions;

use App\Modules\Currency\Feeds\FeedRate;
use App\Modules\Currency\Feeds\RateFeed;
use App\Modules\Currency\Feeds\RateFeedUnavailable;
use App\Modules\Currency\Support\Currencies;
use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Currency\Support\RateNumber;
use App\Modules\Kernel\Tenancy\WorkspaceContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Fetches the rates of a day from the feed into the global rows of `exchange_rates`, which every workspace reads.
 *
 * Rows that cannot be used (a currency we do not have, zero, a negative number, a wrong date) are left out and logged;
 * the rest is stored. A day that is fetched again is updated. When the feed fails, nothing is changed and the failure
 * is thrown to the caller. Not in the activity log, which belongs to a workspace: this belongs to none.
 */
final class UpdateExchangeRates
{
    public function __construct(
        private readonly RateFeed $feed,
        private readonly Currencies $currencies,
        private readonly WorkspaceContext $context,
    ) {}

    /**
     * @param  string|null  $on  YYYY-MM-DD, for a day that was missed; null for the latest rates
     * @return int how many rates were stored
     *
     * @throws RateFeedUnavailable
     */
    public function handle(?string $on = null): int
    {
        // Without a day, the latest may already be tomorrow's date where the source is.
        $latest = $on ?? Carbon::now('UTC')->addDay()->toDateString();

        $rates = [];
        $unknown = [];
        $invalid = [];
        foreach ($this->feed->rates(ExchangeRates::FEED_BASE, $on) as $row) {
            $rate = $this->usable($row, $latest) ? RateNumber::normalise($row->rate) : null;
            if ($rate === null) {
                $invalid[] = mb_substr("{$row->date} {$row->base}/{$row->quote} {$row->rate}", 0, 80);
            } elseif (! $this->currencies->exists($row->quote)) {
                $unknown[] = $row->quote;
            } else {
                // The last one counts when a pair is there twice. In one order, so two runs at once do not deadlock.
                $rates[$row->quote.$row->date] = ['rate_on' => $row->date, 'quote' => $row->quote, 'rate' => $rate];
            }
        }
        ksort($rates);

        if ($invalid !== [] || $unknown !== []) {
            Log::log($invalid !== [] ? 'warning' : 'info', 'Exchange rate feed: rows were left out.', [
                'feed' => $this->feed->name(),
                'invalid' => count($invalid),
                'invalid_rows' => array_slice($invalid, 0, 20),
                'unknown_currencies' => array_slice(array_values(array_unique($unknown)), 0, 50),
            ]);
        }
        if ($rates === []) {
            throw new RateFeedUnavailable("The rate feed [{$this->feed->name()}] gave no usable rate.");
        }

        $this->store(array_values($rates));

        return count($rates);
    }

    private function usable(FeedRate $row, string $latest): bool
    {
        return $row->base === ExchangeRates::FEED_BASE
            && $row->quote !== $row->base
            && preg_match('/^[A-Z]{3}\z/', $row->quote) === 1
            && preg_match('/^(\d{4})-(\d{2})-(\d{2})\z/', $row->date, $date) === 1
            && checkdate((int) $date[2], (int) $date[3], (int) $date[1])
            && $row->date <= $latest;
    }

    /**
     * @param  list<array{rate_on: string, quote: string, rate: string}>  $rates
     */
    private function store(array $rates): void
    {
        $now = now();
        $rows = array_map(fn (array $rate) => [
            'id' => Str::lower((string) Str::ulid()),
            'workspace_id' => null,
            'base' => ExchangeRates::FEED_BASE,
            'source' => $this->feed->name(),
            'created_at' => $now,
            'updated_at' => $now,
            ...$rate,
        ], $rates);

        // Rows without a workspace can be written only with tenancy off (the policies of the table). This is the
        // platform's own job, not a feature working for a workspace, and nothing but this statement runs in it.
        $this->context->withoutTenancy(fn () => DB::transaction(fn () => DB::table('exchange_rates')
            ->upsert($rows, ['workspace_id', 'rate_on', 'base', 'quote'], ['rate', 'source', 'updated_at'])));
    }
}
