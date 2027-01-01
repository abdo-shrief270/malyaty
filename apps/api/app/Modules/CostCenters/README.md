# Cost centers and assets

Cars, homes and other things with running costs (WP-205): what they cost, fuel and odometer, and what is to be remembered. Contract:
`/packages/contracts/openapi/cost_centers.yaml`. Shared by the whole workspace; off at the start.

## For other modules

| Need | Use |
|---|---|
| Keep a `cost_center_id` | `Support\EntryCostCenters`, inside the transaction that writes the row, and `Support\CostCenterUsage::register()` in your provider, so that one in use is not deleted |
| Know that something is due | the event `Events\AssetReminderDue`, once for each time. Every member with `cost_centers.view` may be told |
| Costs | the lines of Transactions, through `PostedLines` of Reports. Nothing is added up here |

`cost_center_id` of a line is this module's: it registers in `Support\Dimensions` of Transactions. Budgets registers in `CostCenterUsage` by itself.
A reminder can name an item of Scheduled, which is not in `requires`, because reminders work without it: this is a named exception to golden
rule 5. While `scheduled` is off no item can be chosen and none is shown.

## Rules

- **The money of a log is its expense.** The log keeps only `transaction_id`. `AssetLog::expense()` is the sum of the lines with this cost center,
  of an expense that stands and that the reader sees. So nothing has to follow a change, a cancellation or a hidden account.
- A log is for everybody, its expense may be private. Others get `expense: null` and are not told why. The activity log never names the
  expense, and has no actor when it is private (`AssetLog::hidesItsMaker()`): who filled up would be who has the account.
- The odometer never goes down from one day to the next (`LogBook::ensureReadingFits()`). Readings of one day can be in any order.
- `Support\FuelUse` says how consumption is counted. Only between two full tanks with an odometer, exact until the answer is rounded. The cost of a
  kilometre leaves out stretches of which the reader does not see all the money, so two members can get different numbers. Of an expense with
  lines in the starting category for fuel or below it only these are fuel money.
- The average of a month leaves out the present one and those before the first expense, and goes back twelve at most.
- The state of a reminder is never stored: it follows from today and the last odometer. `done` counts on from the day and the odometer of doing it, so
  two who say it at once move it on once, and never back: an odometer below the last time is refused. A distance is
  compared with a day as if 40 km were driven a day.
- `announced_at` is set once a reminder was announced, and empty again after it was done, put off or moved, and when the odometer that reached it
  was corrected or deleted (`LogBook::forgetAnnouncements()`). `asset-reminders:announce` runs every hour and
  works on the workspaces where it is eight (`COST_CENTERS_HOUR`).
- An archived cost center takes no new logs, reminders or lines. What is there can still be corrected, and its reminders rest.

## Lock order

1. What `TransactionBook` locks: accounts, then transactions.
2. Categories, then the cost center `for key share` (`EntryCostCenters`), as for every line.
3. The turn at a cost center, `LogBook::takeTurn()`: the row `for no key update`. Logs and new reminders take it.
4. A reminder. Then the balances, at the end of the outermost `together()`.

Deleting a cost center takes its row `for update` and waits for nothing after that.
