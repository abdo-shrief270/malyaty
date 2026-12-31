# Scheduled

What repeats: a salary, rent, subscriptions, other income and expenses, and bills whose amount changes (WP-201, the first
part). The endpoints are in `/packages/contracts/openapi/scheduled.yaml`. Module `scheduled`, not core: it is on for a workspace that is
made now (`Entitlements\Support\PersonaDefaults`), and everybody else switches it on in Features.

**Item** (`scheduled_items`): what, how much, from or into which account, and a `Schedule`. **Occurrence**
(`scheduled_occurrences`): one day of it.

## Rules

- **One schedule, one way to count.** `Support\Schedule` knows every day of it and touches no database. The day of the month is
  that of `starts_on`; a shorter month has its last day, and the next one the right day again. A schedule is replaced as a
  whole, never patched, and a new one begins today or later. What was recorded before keeps its day.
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
  pending one that is cancelled skips the day. A posted one that is cancelled opens it again, and only a person records it anew.
- **An item is private exactly when its account is** (`Listeners\FollowAccount`). A shared item can have a day that was paid from
  a private account. Who does not see that transaction is told `transaction_is_hidden` and nothing else.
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
`Tests/ConcurrencyTest.php` tries this with real processes.

## For other modules

| Need | Use |
|---|---|
| Something that repeats (a certificate's payouts) | `Actions\CreateScheduledItem::handle([...])`, as the body of `POST /scheduled-items` with a `Money`. It checks no permission |
| What is coming (forecast, calendar) | `ScheduledOccurrence::query()->visibleTo($user)->unrecorded()->expected()`. What waits with a transaction is left out, because that has a day of its own |
| Tell somebody (WP-603) | `Events\ScheduledDue` and `Events\ScheduledPosted`, once for each occurrence, after the commit, with ids. Nobody listens yet |

## Later

Loans with interest, gam'eya, card instalments, early settlement, reminders before the day, projects and cost centers on an
item, an item in another currency than its account, and the mobile screens.
