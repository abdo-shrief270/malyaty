# Planning

What a member tries on the forecast, and the plan to pay debts (WP-305). Neither records anything. Contract: `/packages/contracts/openapi/planning.yaml`.
No other module uses it.

## What if

- **It takes `forecast.view` and `accounts.view` besides its own permissions**, because each answer is the forecast. Deleting does not.
- **A scenario is its member's own** (`forecast_scenarios.user_id`). No permission reaches somebody else's, and the activity log shows it to them alone.
- **`Support\WhatIf`** asks the forecast once (`Forecast\Support\Ahead`) and puts the changes on the movements that count, in their order. The list does that for all
  scenarios with one answer of the forecast. A new monthly income is an income to wait for, like a salary.
- **A change without an effect is ignored and named**: a scheduled item that is gone or that the member does not see, a purchase on a day that is over, a currency
  without a rate, a scheduled item in an account whose money does not count, such as a credit card. What is after the last day of the forecast is not named.
- An item that the member does not see is refused like one that does not exist when a scenario is saved, unless it was in the scenario already.
- One item is in one change at most.

## The debt plan

`GET /debt-plan`, worked out each time (`Debts\DebtPlan`). Nothing of it is stored, also not the method and the extra money: those are the client's to remember. It takes `planning.view`, and of
each part the right to see that; `leaves_out` names the parts the member may not see.

- **`Debts\Debts` is the registry**, as `Holdings\Support\Liabilities` is for net worth. `Debts\Sources` reads the cards (`CreditCards\Support\Cards`), loans and instalments (`Scheduled\Support\OpenDebt`)
  and payable dues, each as its own module works it out. Only `scheduled` and the dues are below this module. Cards are read while their module is on: a named exception, see `module.php`.
  While it is off, their accounts are debts without terms, for who sees accounts. An archived card that still owes counts, as in net worth.
- **What is a debt.** Of the dues only the kinds `loan` and `other`: a bill and a claim are paid once, and nobody plans them. No gam'eya, which is saving. Instalments on a card count as
  what they are, and the card without them, because they are not on it yet. Money borrowed that is a due and also planned as a loan is two records, and counts twice: nothing says that they are the same.
- **`Debts\Payoff` is the sum**, month by month in whole minor units, without the database. First what each debt asks for, then the extra money with what ended debts free, in the order of the method, then the
  interest of the cards. `Tests/PayoffTest.php` has it worked out by hand, with the numbers of the agreed screen.
- **The least of a card** is that of the statement in the month of its day to pay, and then the percentage of what is owed, never below that of what is owed now (`CardTerms`). The app knows only the percentage the bank asks for, and 5% of a debt that grows by 3% a month would take 55 years. Banks have a least
  amount as well. "Paying only the least" is meant like this too, so what somebody keeps is rather too little than too much.
- **Interest of a card** is that of `Suggestions`: on what was not paid on the day to pay, and in the first month not on what was bought since the statement. Recorded already for a
  statement of this month, it is a part of what is owed, and that month has no other. A card without terms has none in any sum, and the page says so.
- **A loan with `reducing`** has interest on what is left, so each extra pound lowers it. Scheduled itself cannot take a part earlier, only all of it (`SettleEarly`), so this is what a bank
  does that takes parts.
- **A loan with `flat`** keeps the interest of each payment until what is left can be paid at once. Then the interest of the payments to come is saved, because `SettleEarly` does not ask for it. A bank may ask for a
  fee, which nobody knows here. Its percentage says too little (it is of the whole loan until the end), so its cost is the interest that is still to come, by what is owed meanwhile.
  Most of what is paid early on it saves nothing until the end, so the most expensive first has it after every debt on which each pound saves (`Debt::savesWithEach`). That is usually the cheapest order, and not always.
- **What an ended debt frees** counts from the next month on, but not before the month of its first payment: until then nobody has that money. For a loan and instalments what a month of them came to, for a card its least, for a due nothing, because it was paid once.
- **`never_ends`** when the payments do not cover the interest, or not within 50 years. Then no sum of interest is told. A due without a day and a card without settings have `no_payment`: only
  extra money and what others free pays them.
- **Currencies**: all at the rate of today, and a debt without a rate is named in `without_rate` and is in no sum.

## Lock order

A new scenario takes a turn for its member in the workspace first (`SaveScenario::holdPlace`), so that there are never more than twenty.
