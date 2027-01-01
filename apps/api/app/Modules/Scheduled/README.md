# Scheduled

What repeats: a salary, rent, subscriptions, other income and expenses, and bills whose amount changes (WP-201, the first
part). The endpoints are in `/packages/contracts/openapi/scheduled.yaml`. Module `scheduled`, not core: it is on for a workspace that is
made now (`Entitlements\Support\PersonaDefaults`), and everybody else switches it on in Features.

**Item** (`scheduled_items`): what, how much, from or into which account, and a `Schedule`. **Occurrence**
(`scheduled_occurrences`): one day of it.

## Rules

- **One schedule, one way to count.** `Support\Schedule` knows every day of it and touches no database. The day of the month is
  that of `starts_on`; a shorter month has its last day, and the next one the right day again. A schedule is replaced as a
  whole, and a new one begins today or later. What was recorded before keeps its day. One with the first day and the rhythm of the
  item only ends at another time: it still counts from that first day, so the 31st stays the 31st after an edit in April.
- **Days are written 18 months ahead**, and always at least the next one. The daily job adds the missing ones.
- **`upcoming`, `due` and `overdue` are not stored.** `$occurrence->stateOn($today)`, with `ExchangeRates::today()`: the day of
  the workspace.
- **The daily job** (`scheduled:process`, hourly, for the workspaces where it is `scheduled.hour`) records what is due: a posted
  transaction for `auto`, a pending one for `confirm`. It catches up on seven days. What is older, what somebody took back and
  what was opened again waits for a person (`needs_person`). What cannot be recorded says why (`problem`: a closed account, no
  exchange rate, ...), is tried again every day, and stops nothing else.
- **It records for who made the item**, and for the workspace when they have left. In a private account it goes on for nobody
  but its owner.
- **An occurrence follows its transaction**, wherever that is changed (`Listeners\FollowTransaction`): posted, it is done. A
  pending one that is cancelled skips the day. A posted one that is cancelled opens it again: once its day has come only a person
  records it anew, and one that was paid ahead is recorded on its day, as planned. A day that opens again has the price of today.
- **An item is private exactly when its account is** (`Listeners\FollowAccount`). A shared item can have a day that was paid from
  a private account. Who does not see that transaction is told `transaction_is_hidden` and nothing else. When an item moves from
  a private to a shared account, what was recorded until then stays its owner's (`scheduled_occurrences.owner_user_id`).
- **Planning takes the right to record.** Adding and changing an item need `transactions.create`, and skipping or deleting need
  the right to cancel what waits. A role that loses it later does not stop what repeats already.
- **An item that is over is not paused any more.** Opening one of its days again makes it active.
- **Only the plan is here.** Changing an amount changes the days nothing was recorded for. Deleting an item cancels what still
  waits and leaves what was recorded.

## Lock order

1. accounts, transactions, and the contact, category and tags of a transaction, inside `TransactionBook::together()`
2. the turn: `Support\ScheduledBook::takeTurn()`, one advisory lock for each workspace until the commit
3. our own rows. They need no lock, because everybody who writes them has the turn
4. the balances, at the end of the outermost `together()`, and after them the turn of the dues

So an occurrence is read **without** the turn before its transaction is made, and looked at again in `ScheduledBook::tie()`. If
something was different: `409 occurrence_changed`, and nothing is recorded. After `takeTurn()` lock no account and no transaction.
Whoever takes back more than one transaction locks them all first (`Actions\DeleteScheduledItem`).
One exception: when an account is hidden or shared, `FollowAccount` has the turn while Transactions changes the transactions of that
account. Everybody else who wants those holds the account first, which is locked then.

`Tests/ConcurrencyTest.php` tries this with real processes.

## For other modules

| Need | Use |
|---|---|
| Something that repeats (a certificate's payouts) | `Actions\CreateScheduledItem::handle([...])`, as the body of `POST /scheduled-items` with a `Money`. It checks no permission |
| What is coming (forecast, calendar) | `ScheduledOccurrence::query()->visibleTo($user)->unrecorded()->expected()`. What waits with a transaction is left out, because that has a day of its own |
| Tell somebody | Done by `Support\ScheduledNotifications`. `Events\ScheduledDue` and `Events\ScheduledPosted` come once for each occurrence, `Events\ScheduledTried` each time the app itself tried to record one; after the commit, with ids |

## Later

Loans with interest, gam'eya, card instalments, early settlement, projects and cost centers on an
item, an item in another currency than its account, and the mobile screens.
