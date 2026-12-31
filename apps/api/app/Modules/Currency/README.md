# Currency (module `multi_currency`)

Currencies, the daily exchange rates and a workspace's own rates (WP-101). The endpoints are in
`/packages/contracts/openapi/currency.yaml`. The classes below are for the other modules. They work while `multi_currency` is
off, because old foreign amounts still have to be read, and they need a bound workspace.

| Need | Use |
|---|---|
| The rate between two currencies on a day | `Support\ExchangeRates::rate('USD', 'EGP', '2026-03-31')` gives a `Support\Rate`: `rate` ("54.23000000", one USD in EGP), `rateOn`, `source` (`override`, `feed`, `same`, `typed`), `provider`, `derived`. Without a day: today in the workspace's timezone |
| The same, when no rate is an answer too | `ExchangeRates::find(...)` gives null |
| Many currencies in one | `ExchangeRates::against('EGP', ['USD', 'EUR'], $on)`, two queries for all of them. A currency without a rate is left out |
| Convert money at the rate of a day | `ExchangeRates::convert(Money::of(1000, 'USD'), 'EGP', $on)`, or `Rate::convert($money)` for many amounts at one rate |
| A rate a person typed, either way round | `ExchangeRates::typed('LBP', 'USD', '89500', per: 'USD')` is "1 USD = 89,500 LBP" for an amount in LBP: a `Rate` like a looked-up one, with no digit lost. Without `per` the number is the price of one unit of the first currency |
| Convert at a typed rate | `ExchangeRates::convertAt($money, 'USD', '89500', per: 'USD')`, the same in one step |
| A changed amount on an old row | `ExchangeRates::reconvert($new, $oldAmount, $oldBaseAmount, $fxRate, $on)`, see below |
| Validate a typed rate or a currency | `['bail', 'required', 'string', new Rules\TypedRate]` (above zero, at most 8 decimals, no exponent, no JSON number) and `new Rules\KnownCurrency` |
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
- **A row that stores `base_amount` and `fx_rate`.** Take both from one `Rate`, looked up or typed:
  `$rate->convert($money)` is the `base_amount`, `$rate->rate` is the `fx_rate`. `convert()` works with all the digits;
  `rate` is rounded to the eight decimals of the column and is there to show and to remember. **Never calculate
  `base_amount` from a stored `fx_rate`:** 1 IRR is 1/1400000 USD, stored as 0.00000071, and 1.4bn IRR would be 994.00
  USD instead of 1,000.00. `convertAt()` is for a number a person typed.
- **A changed amount on an old row.**
  - The request brings a rate, or the currency or the date changes: a new `Rate` as for a new row; store both columns.
  - Only the amount changes: `reconvert()` gives the new `base_amount` and `fx_rate` stays. It uses the rate of the
    row's day with all its digits if that is what the row was saved with, then `fx_rate` if that explains the old
    `base_amount`, else the proportion of the old `base_amount` to the old amount. The last one is as exact as the old
    amounts are large. A row that has to stay exact for a rate typed as "1 USD = 89,500 LBP" must keep the typed number
    and its direction itself and call `typed()` with them again.
  - The amount does not change: leave both columns alone, also when the rates of that day have changed since.
- **Overrides.** Only for pairs with the workspace's base currency, in either direction (422 on `quote` otherwise).
- **Dates.** The endpoints take days from 2000-01-01 to today. The classes take any day: a future one gets the latest
  known rate.

## The feed

`Jobs\FetchExchangeRates` runs daily at `CURRENCY_FETCH_AT` (17:00 UTC). When the source fails, the rates that are
stored stay and count, the failure is reported, and the job tries again for about seven hours. When an answer has no
usable rate of a currency whose latest stored rate is more than five days old, the rest is stored and one warning
names those currencies (`latest_rates`).

```
php artisan currency:fetch-rates                                    # the latest rates, now
php artisan currency:fetch-rates --date=2026-01-31                  # a day that was missed
php artisan currency:fetch-rates --from=2024-01-01 [--to=2024-12-31]  # every day of a range
```

A new installation has no history: run it once with `--from` set to the first day people will enter transactions for
(2000-01-01 at the earliest), or older foreign amounts answer `exchange_rate_missing`. A range is loaded oldest first,
31 days a request with a second in between, each stored before the next. When it breaks off it prints the command that
continues it; running a range again only updates the same rows.

The source is Frankfurter. Another one is a class that implements `Feeds\RateFeed` (a day and a range), an entry for it in
`config/currency.php`, and `CURRENCY_FEED`. Its rates have to be per USD.

| Setting | Default |
|---|---|
| `CURRENCY_FEED` | `frankfurter` |
| `CURRENCY_FRANKFURTER_URL` | `https://api.frankfurter.dev/v2` |
| `CURRENCY_FRANKFURTER_TIMEOUT` | `15` (seconds) |
| `CURRENCY_FETCH_AT` | `17:00` (UTC) |
