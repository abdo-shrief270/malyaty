# Planning

What a member tries on the forecast, without recording anything (WP-305, the first half). Contract: `/packages/contracts/openapi/planning.yaml`.
No other module uses it. The plan to pay debts comes here later.

## Rules

- **It takes `forecast.view` and `accounts.view` besides its own permissions**, because each answer is the forecast. Deleting does not.
- **A scenario is its member's own** (`forecast_scenarios.user_id`). No permission reaches somebody else's, and the activity log shows it to them alone.
- **`Support\WhatIf`** asks the forecast once (`Forecast\Support\Ahead`) and puts the changes on the movements that count, in their order. The list does that for all
  scenarios with one answer of the forecast. A new monthly income is an income to wait for, like a salary.
- **A change without an effect is ignored and named**: a scheduled item that is gone or that the member does not see, a purchase on a day that is over, a currency
  without a rate, a scheduled item in an account whose money does not count, such as a credit card. What is after the last day of the forecast is not named.
- An item that the member does not see is refused like one that does not exist when a scenario is saved, unless it was in the scenario already.
- One item is in one change at most.

## Lock order

A new scenario takes a turn for its member in the workspace first (`SaveScenario::holdPlace`), so that there are never more than twenty.
