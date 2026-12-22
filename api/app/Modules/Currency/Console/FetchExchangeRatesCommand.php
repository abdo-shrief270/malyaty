<?php

namespace App\Modules\Currency\Console;

use App\Modules\Currency\Actions\UpdateExchangeRates;
use App\Modules\Currency\Feeds\RateFeedUnavailable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

/** For the first rates of a new installation and for a day the daily job missed. */
final class FetchExchangeRatesCommand extends Command
{
    protected $signature = 'currency:fetch-rates {--date= : A day as YYYY-MM-DD; the latest rates when it is left out}';

    protected $description = 'Fetch exchange rates from the feed now';

    public function handle(UpdateExchangeRates $update): int
    {
        $date = $this->option('date');
        if ($date !== null && Validator::make(['date' => $date], ['date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today']])->fails()) {
            $this->components->error('The date must be a day like 2026-01-31, not later than today.');

            return self::INVALID;
        }

        try {
            $stored = $update->handle($date);
        } catch (RateFeedUnavailable $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $this->components->info("{$stored} rate(s) stored.");

        return self::SUCCESS;
    }
}
