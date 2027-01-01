# Forecast

What can be spent until the next income, and the balance of each day to come (WP-302). Contract: `/packages/contracts/openapi/forecast.yaml`.
Calendar and Planning use the same movements, and Calendar also while this module is off.

## For other modules

| Need | Use |
|---|---|
| Add what a module expects to move | a class that implements `Contracts\ForecastContributor`, named in the manifest: `'forecast_contributor' => StatementsContributor::class` |
| What a member has and what is coming | `Support\Ahead::until($day)`, an `Outlook` with valued `Movement`s. It asks no permission: check your own first. Without `accounts.view` it has nothing in the accounts. Show a list from `coming()`, because `movements` also has what is only set aside |
| The balances of the days | `Support\Curve::of($outlook, $movements, $perDay)` |
| Add amounts that may be very large | `Support\Sum::of()` |

A contributor gives the amount (above zero when it comes in), the day it was planned for, a group and its record. `Window` says for whom, until when,
and whether a card is paid in full or with the least. A credit card's statement is a movement without an account (CreditCards, "In the forecast").

## Rules

- **What counts** is decided in `Ahead` alone: shared and own private accounts that are open and have `include_in_safe_to_spend`, without credit cards.
  A movement in another account is listed with `counts: false`. One that names no account counts, and so does what is planned in an account that was closed.
- **Two members can have two answers.** A contributor reads through `visibleTo`, and is asked only when its module is on and the member has its
  permission. Nothing says that something was left out because it is somebody else's.
- **The numbers stand on the balances**, so they take `accounts.view` besides `forecast.view`, and the widgets are empty without it. `everyday` takes `transactions.view`.
- **Nothing twice.** An occurrence counts while nothing was recorded for it, and its pending transaction from then on. A due counts without the payments
  that wait or are drafts, and those count as transactions. Other drafts count nowhere.
- **A transfer** between two accounts that count is nothing. Of any other one only the side in an account that counts is there.
- **What is late counts today.** `Movement::$plannedOn` keeps its day.
- **The next income** is a salary or another income that repeats, after today. What someone owes is not, and neither is a loan that is paid back or the turn of a
  gam'eya. The turn is money in on its day, but it comes once: if it ended the time, somebody would be told to spend by it what has to last until the salary. What goes out on that day is taken off too.
- **A salary that is due and not confirmed** is in `waiting_income` and not in the amount. Until somebody confirms it, nobody knows that it came.
- **Everything at the rate of today**, and what has no rate is left out and named.
- **Goals** give what `suggested_monthly` says while the workspace wants them counted: what is left of this month's part now, the next ones on the 1st.
  What waits to go to the account of a goal is taken off first. What was put aside already and is still in an account that counts stays off, until the goal is
  archived: a movement with `isSetAside`, which no list shows. Without a transaction the money is where the goal is kept. Goals is
  not in `requires`, because the forecast works without it: a named exception to golden rule 5.
- **Everyday spending** is the average of the last three whole months, in the accounts that count and with credit cards, without what a scheduled item recorded.

## Switching on

`Listeners\SwitchOnWithScheduledItem` tells `AutoEnableModules` that a shared scheduled item was made, after the commit, for every module with
`scheduled_item.created` in `auto_enable_on`. A private one tells nothing, because everybody sees which modules are on. The answer to `POST /scheduled-items`
does not name what was switched on.
