<?php

namespace App\Modules\Currency\Console;

use App\Modules\Currency\Actions\UpdateExchangeRates;
use App\Modules\Currency\Feeds\RateFeedUnavailable;
use App\Modules\Currency\Support\ExchangeRates;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Sleep;

/** For the first rates and the history of a new installation, and for days the daily job missed. */
final class FetchExchangeRatesCommand extends Command
{
    /** Days asked for at once: one request and one transaction, about 5,000 rows. */
    private const int DAYS_PER_REQUEST = 31;

    protected $signature = 'currency:fetch-rates
        {--date= : A day as YYYY-MM-DD; the latest rates when no day is given}
        {--from= : The first day of a range, from 2000-01-01. Safe to run again}
        {--to= : The last day of the range; today when it is left out}';

    protected $description = 'Fetch exchange rates from the feed now';

    public function handle(UpdateExchangeRates $update): int
    {
        $given = array_filter(['date' => $this->option('date'), 'from' => $this->option('from'), 'to' => $this->option('to')], is_string(...));
        $valid = Validator::make($given, [
            'date' => ['sometimes', 'required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'from' => ['sometimes', 'required', 'date_format:Y-m-d', 'after_or_equal:'.ExchangeRates::FIRST_DAY, 'before_or_equal:today'],
            'to' => ['sometimes', 'required', 'date_format:Y-m-d', 'after_or_equal:from', 'before_or_equal:today'],
        ])->passes();

        if (! $valid) {
            $this->components->error('A date must be a day like 2026-01-31, not later than today. A range starts on '.ExchangeRates::FIRST_DAY.' or later, and does not end before it starts.');

            return self::INVALID;
        }
        if (isset($given['to']) && ! isset($given['from']) || isset($given['date'], $given['from'])) {
            $this->components->error('Give --date for one day, or --from with an optional --to for a range.');

            return self::INVALID;
        }

        if (isset($given['from'])) {
            return $this->range($update, CarbonImmutable::parse($given['from']), CarbonImmutable::parse($given['to'] ?? 'today'));
        }

        try {
            $stored = $update->handle($given['date'] ?? null);
        } catch (RateFeedUnavailable $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $this->components->info("{$stored} rate(s) stored.");

        return self::SUCCESS;
    }

    /** A month at a time, oldest first, each stored before the next is asked for. */
    private function range(UpdateExchangeRates $update, CarbonImmutable $from, CarbonImmutable $to): int
    {
        $total = 0;
        for ($start = $from; $start->lte($to); $start = $end->addDay()) {
            $end = $start->addDays(self::DAYS_PER_REQUEST - 1)->min($to);
            if ($start->gt($from)) {
                // The source is a free service.
                Sleep::for(1)->second();
            }

            try {
                $stored = $update->between($start->toDateString(), $end->toDateString());
            } catch (RateFeedUnavailable $e) {
                $this->components->error($e->getMessage());
                $this->components->warn("{$total} rate(s) stored. Continue later with --from={$start->toDateString()} --to={$to->toDateString()}");

                return self::FAILURE;
            }

            $total += $stored;
            $this->components->twoColumnDetail("{$start->toDateString()} to {$end->toDateString()}", "{$stored} rate(s)");
        }

        if ($total === 0) {
            $this->components->error('The feed has no rates for these days.');

            return self::FAILURE;
        }
        $this->components->info("{$total} rate(s) stored.");

        return self::SUCCESS;
    }
}
