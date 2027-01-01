<?php

namespace App\Modules\Holdings\Console;

use App\Modules\Currency\Feeds\RateFeedUnavailable;
use App\Modules\Currency\Support\ExchangeRates;
use App\Modules\Holdings\Actions\UpdateMetalPrices;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Sleep;

/** For the first prices and the history of a new installation, and for days the daily job missed. */
final class FetchMetalPricesCommand extends Command
{
    /** Days asked for at once. */
    private const int DAYS_PER_REQUEST = 31;

    protected $signature = 'holdings:fetch-metal-prices
        {--from= : The first day of a range, from 2000-01-01; the latest prices when it is left out. Safe to run again}
        {--to= : The last day of the range; today when it is left out}';

    protected $description = 'Fetch the prices of gold and silver from the feed now';

    public function handle(UpdateMetalPrices $update): int
    {
        $given = array_filter(['from' => $this->option('from'), 'to' => $this->option('to')], is_string(...));
        $valid = Validator::make($given, [
            'from' => ['required_with:to', 'date_format:Y-m-d', 'after_or_equal:'.ExchangeRates::FIRST_DAY, 'before_or_equal:today'],
            'to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:from', 'before_or_equal:today'],
        ])->passes();
        if (! $valid) {
            $this->components->error('A date must be a day like 2026-01-31, not later than today, and --to needs --from.');

            return self::INVALID;
        }

        $stored = 0;
        $start = isset($given['from']) ? CarbonImmutable::parse($given['from']) : null;
        $last = CarbonImmutable::parse($given['to'] ?? 'today');
        try {
            do {
                $end = $start?->addDays(self::DAYS_PER_REQUEST - 1)->min($last);
                $stored += $update->handle($start?->toDateString(), $end?->toDateString());
                $start = $end?->addDay();
                // The source is a free service.
                $goesOn = $start !== null && $start->lte($last);
                if ($goesOn) {
                    Sleep::for(1)->second();
                }
            } while ($goesOn);
        } catch (RateFeedUnavailable $e) {
            $this->components->error($e->getMessage());
            $this->components->warn("{$stored} price(s) stored.".($start === null ? '' : " Continue later with --from={$start->toDateString()}"));

            return self::FAILURE;
        }
        $this->components->info("{$stored} price(s) stored.");

        return self::SUCCESS;
    }
}
