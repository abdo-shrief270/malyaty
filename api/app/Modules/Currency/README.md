# Currency (module `multi_currency`)

Currencies, the daily exchange rates and a workspace's own rates (WP-101). The endpoints are in
`/contracts/openapi/currency.yaml`. The classes below are for the other modules. They work while `multi_currency` is
off, because old foreign amounts still have to be read, and they need a bound workspace.

| Need | Use |
|---|---|
| The rate between two currencies on a day | `Support\ExchangeRates::rate('USD', 'EGP', '2026-03-31')` gives a `Support\Rate`: `rate` ("54.23000000", one USD in EGP), `rateOn`, `source` (`override`, `feed`, `same`), `provider`, `derived`. Without a day: today in the workspace's timezone |
| The same, when no rate is an answer too | `ExchangeRates::find(...)` gives null |
| Many currencies in one | `ExchangeRates::against('EGP', ['USD', 'EUR'], $on)`, two queries for all of them. A currency without a rate is left out |
| Convert money at the rate of a day | `ExchangeRates::convert(Money::of(1000, 'USD'), 'EGP', $on)`, or `Rate::convert($money)` for many amounts at one rate |
| Convert money at a given rate | `ExchangeRates::convertAt($money, 'EGP', '54.23')` |
| The minor units of a currency | `Support\Currencies::minorUnit('KWD')` is 3 |
| Whether a currency can be used | `Support\Currencies::exists($code)` |
| Tests | `Testing\Rates::feed('2026-03-31', ['EGP' => '54.23'])` (per USD) and `Testing\Rates::override($workspace, '2026-03-31', 'USD', 'EGP', '60')`. A test database has no rates until a test puts them there |

## Rules

- **Order of the lookup.** The workspace's override for the day, the feed for the day, the most recent earlier day of
  the feed. `rateOn` says which day it was. An override counts for its own day and its own pair, in both directions; it
  does not change the cross rates of other pairs. The feed is stored per USD, every other pair is derived; a cross rate
  is dated by the older of its two rows.
- **No rate.** `422 exchange_rate_missing` with `base`, `quote` and `on` in the details. Nothing is converted at 1. A
  module whose endpoint can answer this declares it in its own contract.
- **Rounding.** Half away from zero, to a whole minor unit of the target. Integers and decimal strings only.
- **A row that stores `fx_rate`.** `rate` has the eight decimals of the column, but `convert()` works with all the
  digits of a derived rate, so on a large amount the two can differ by a few minor units (1 LBP is 1/89500 USD, stored
  as 0.00001117). Where a rate and its result are stored side by side, calculate the result from what is stored:
  `convertAt($money, $base, $row->fx_rate)`. For totals that are only shown, use `convert()`.
- **Dates.** The endpoints take days from 2000-01-01 to today. The classes take any day: a future one gets the latest
  known rate.

## The feed

`Jobs\FetchExchangeRates` runs daily at `CURRENCY_FETCH_AT` (17:00 UTC). When the source fails, the rates that are
stored stay and count, the failure is reported, and the job tries again for about seven hours. For the first rates of a
new installation, or a day that was missed:

```
php artisan currency:fetch-rates [--date=2026-01-31]
```

The source is Frankfurter. Another one is a class that implements `Feeds\RateFeed`, an entry for it in
`config/currency.php`, and `CURRENCY_FEED`. Its rates have to be per USD.

| Setting | Default |
|---|---|
| `CURRENCY_FEED` | `frankfurter` |
| `CURRENCY_FRANKFURTER_URL` | `https://api.frankfurter.dev/v2` |
| `CURRENCY_FRANKFURTER_TIMEOUT` | `15` (seconds) |
| `CURRENCY_FETCH_AT` | `17:00` (UTC) |
