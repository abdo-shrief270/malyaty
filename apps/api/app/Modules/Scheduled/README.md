# Scheduled

What repeats: a salary, rent, subscriptions, other income and expenses, bills whose amount changes, and what is paid in parts:
loans, instalments and a gam'eya (WP-201). The endpoints are in `/packages/contracts/openapi/scheduled.yaml`. Module `scheduled`, not core: it is on for a workspace that is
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

## What is paid in parts

`ScheduledItem::PLANS`: `loan`, `installment`, `card_installment`, `gameya`. Each has an end, and `Support\Plan` knows every payment from the terms
alone. The preview shows them and saving writes them, all at once and not 18 months ahead, so both say the same.

- **Whole minor units, and the parts add up** (`Support\LoanParts`, BcMath). `flat`: interest on the whole principal for the whole time, and both are
  spread evenly. `reducing`: equal payments, each with the interest of what is left, rounded half up. The last payment takes the rest. A period is a part
  of a year: 12 months, 52 weeks, 365 days. A rate for which rounding would decide the payments is refused.
- **What counts.** The principal of a loan is money that changes hands: it is in the categories of PeopleLedger that do not count (they are there while
  that module is off, too), and the interest is a line of its own that does. A gam'eya is saving, in and out, in `gameya_paid` and `gameya_received`, which
  do not count either. All of these categories are made when the module is switched on (or by the daily job, for who had it before): one that appeared with the first payment would
  tell the others of a loan or a gam'eya in a private account. Instalments are spending, month by month, in the category of the item, and the fee of the bank is a second line.
- **The terms are fixed from the first payment on** that is recorded, waits or was skipped. Before that a change makes all days anew. Somebody who pays
  another amount pays more interest, or more to the bank, never more principal, and never less than it: that is so for loans and instalments. The transaction
  of such a payment keeps its amount (a `TransactionHold`): the amount is given when it is confirmed.
- **Owed is what is open.** `Actions\SettleEarly` records one transaction for all of it, on the first open payment; the others are skipped with
  `settled_with_id`. Without an amount it is `plan.to_settle`: what is left, with the interest of payments whose day has come and the fee of a card. Cancelling that transaction opens all of them. A payment that somebody skips is not owed here any more.
- **A pause does not skip what is owed.** After it those days are overdue.
- **The direction is that of the occurrence**, not of the item: the turn of a gam'eya comes in while the item goes out.
- **A purchase on a card can become instalments** (`purchase_id`): it is cancelled and its amount is divided (`Support\Purchase`). One with a project, a cost center or a department is
  refused, because a payment has none, and one that is split over categories needs one that is chosen. **Deleting the item removes the debt**: what was not paid by then is owed nowhere
  any more, and the purchase stays cancelled. Record it again by hand.
- **Money that was borrowed** and arrives is not recorded: that transaction is added by hand.

## Lock order

1. accounts, transactions, and the contact, category and tags of a transaction, inside `TransactionBook::together()`
2. the turn: `Support\ScheduledBook::takeTurn()`, one advisory lock for each workspace until the commit
3. our own rows. They need no lock, because everybody who writes them has the turn
4. the balances, at the end of the outermost `together()`, and after them the turn of the dues

So an occurrence is read **without** the turn before its transaction is made, and looked at again in `ScheduledBook::tie()`. If
something was different: `409 occurrence_changed`, and nothing is recorded. After `takeTurn()` lock no account and no transaction.
Whoever takes back more than one transaction locks them all first (`Actions\DeleteScheduledItem`). `Actions\SettleEarly` also records its own before it cancels those that wait, because the first
one that is cancelled takes the turn. A system category that may be missing all the same is asked for before all of this (`Support\EntryLines`).
One exception: when an account is hidden or shared, `FollowAccount` has the turn while Transactions changes the transactions of that
account. Everybody else who wants those holds the account first, which is locked then.

`Tests/ConcurrencyTest.php` tries this with real processes.

## For other modules

| Need | Use |
|---|---|
| Something that repeats (a certificate's payouts) | `Actions\CreateScheduledItem::handle([...])`, as the body of `POST /scheduled-items` with a `Money`. It checks no permission |
| What is coming (forecast, calendar) | `ScheduledOccurrence::query()->visibleTo($user)->unrecorded()->expected()`. What waits with a transaction is left out, because that has a day of its own. Go by the `direction` of the occurrence |
| What is still owed on loans and instalments (net worth, a debt plan) | `Support\OpenDebt::of($userId)`: for each item what is left, what is to pay by today, its rate, the next payment and the last day. `::owedOn($userId, $days)`: what was left on days that passed. `::payments($userId)`: each open payment with its principal and interest (the debt plan) |
| What instalments keep of the limit of a card | `Support\OpenDebt::keptOnCards($accountIds)` |
| Tell somebody | Done by `Support\ScheduledNotifications`. `Events\ScheduledDue` and `Events\ScheduledPosted` come once for each occurrence, `Events\ScheduledTried` each time the app itself tried to record one; after the commit, with ids |

## Later

Projects and cost centers on an item, an item in another currency than its account, and a rate that
changes during a loan. On the phone: loans, instalments and gam'eya.
