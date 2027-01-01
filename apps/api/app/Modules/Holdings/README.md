# Holdings

What people own besides money in accounts, the prices of gold and silver, and the net worth (WP-202). The rules are in
`packages/contracts/openapi/holdings.yaml`. The module is off in a new workspace.

- **Nothing a holding is worth is stored.** `Support\HoldingWorth` works it out from the grams and the price of the day, or from the
  estimates (`holding_valuations`) and what was paid. So a price or an estimate that comes late is right at once, and there is no job that
  revalues anything.
- **Prices.** `Jobs\FetchMetalPrices` asks `Feeds\MetalFeed` every day for dollars an ounce and stores dollars a pure gram, as global rows.
  The feed is the one of the exchange rates, asked about `XAU` and `XAG` (`Feeds\OuncesOfRateFeed`). To use another source, bind another
  `MetalFeed`. `php artisan holdings:fetch-metal-prices --from=2026-01-01` fills in a history. `Support\MetalPrices` has the price of a day
  in the currency of the workspace; its own price (`metal_prices` with a workspace) wins on its day.
- **Net worth.** `Support\NetWorth` works out any days at once for the acting member, and the history is thirteen of them. There are no
  snapshots: a stored sum of everybody's would tell one member of another's private money, and one for each member would be wrong as soon as
  something is hidden, shared or entered for a day that has passed.
- **What another module knows to be owed** it registers in `Support\Liabilities` (see there). Loans and instalments of Scheduled are there already, those of a card too: the
  balance of the card has only the payments that were recorded, so each is owed once. Money that others owe is not part of the net worth.
- **Payouts.** `Support\PayoutPlan` keeps a scheduled income for what a certificate pays. Scheduled is not in `requires`, and neither is CreditCards, which says by when a card is to pay: without Scheduled nothing
  is planned, and the answer says so. The holding is as private as the account it pays into, and so is the plan. Later the account may be shared and the holding not:
  `Listeners\DropPayoutPlans` deletes the plan before Scheduled hands it to everybody, and nothing about a private holding is written to a shared item. A change pushes only what it changes.

Lock order: the holding, then accounts, transactions and the turn of Scheduled. Nobody who holds one of those waits for a holding.

In tests: `Testing\Metals::feed()` and `::own()`.
