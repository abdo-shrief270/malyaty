# Budgets

How a workspace plans its spending (WP-206). Contract: `/packages/contracts/openapi/budgets.yaml`. Shared by the whole workspace; can be
switched off.

## For other modules

| Need | Use |
|---|---|
| Money that is put aside without being spent | `Support\SavingsSources::register('<module>', '<module>.view', ...)`. It counts as savings in the mode `percentage`, for members who hold the permission |
| Know that a threshold was reached | the event `Events\BudgetThresholdReached`. Read who may be told before you tell anybody. Members are told by this module, see "What members are told" |
| The current mode | `workspaces.budget_mode`. Written only by `Actions\SwitchBudgetMode` |

It adds itself to `Support\ProjectUsage` of Projects and `Support\CostCenterUsage` of CostCenters, so that none with a budget is deleted. They are not in `requires`, because
budgets work without it: this is a named exception to golden rule 5. So are the names of projects in `Support\AlertReader`.

## What counts

Only `Support\Spending` adds up transactions, and it takes them from Reports' `PostedLines`: posted, by `base_amount`, by calendar month of
`occurred_on`, without transfers, and only what the acting member may see. So each member has their own numbers. What is spent is counted
when somebody asks: nothing is stored that could go wrong when an old transaction changes.

## Modes

- `budget_mode_changes` says from which month on which mode holds. `BudgetBook::modeIn()` gives the mode of a month and since when it holds
  without a break. A switch replaces what was set earlier in the same month, so going back leaves the table as it was.
- Nothing planned is deleted by a switch. What is left over does not come along from an earlier time in the same mode: envelopes begin
  empty, and `rollover` of a limit begins at zero. Budgets for projects and cost centers know no modes.

## Numbers

- `budget_amounts` has the amount of a budget by the month it starts to hold. A budget that is taken away ends with last month when it has a
  past, so the months before still show it.
- `LimitStatus`: limits, and budgets of projects and cost centers. `EnvelopeStatus`: envelopes, with the sentence they are held to.
  `GroupStatus`: needs, wants and savings; their targets are rows in `budgets` with the scope `budget_group`.
- Spending without an envelope works like an envelope with nothing in it and no `rollover`: next month it is taken from what can be allotted.
- Numbers are `BcMath\Number`, because a sum over years can be more than an int. They turn into `Money` in the answer.

`Tests/SlowPlan.php` counts all of it again in the simplest way, and `PlanPropertyTest` holds the module to that.

## Alerts

`WatchSpending` hears of an expense that is posted or changed, and queues `CheckBudgets` for each category, project and cost center of its
lines, once for a short time. After shared spending `RaiseBudgetAlerts` looks first as nobody, so at what is shared: that is for everybody.
Then as each member who has private spending: what only that reached is raised with their `for_user_id`. After private spending it looks
only as its owner, and nothing is raised for the others. Members without `budgets.view` are left out. A row in `budget_alerts` under a
unique key keeps each from being raised twice.

Setting a budget, changing its amount and filling an envelope raise nothing. A threshold that was passed before is told with the next
shared spending. What was put aside for goals counts in no alert: not everybody who is told may know of it.

## What members are told

`TellAboutThreshold` hands each alert to Notifications; `Support\BudgetNotifications` is the kind `budget.threshold`, in the group `budgets`.

- **The subject is the alert**, not the budget: `BudgetAlert::visibleTo()` leaves out what has somebody else's `for_user_id` before anything of it is
  read. So the others get no row, no count, no push and no email, also when one is made for them by mistake. Read alerts only through it.
- **Name and amount** come from `Support\AlertReader` when it is read: what is spent as the reader sees it then. A project is named, and told about, only to
  members who see projects, and about a cost center likewise. An alert about a plan that does not hold in its month any more has no amount.
- **Once**: an alert exists once, and is told once. Nobody is told twice of a threshold that they reached for themselves before everybody did. What passes
  several thresholds in one go is told as the highest one, for which all of them are raised in one transaction.
- **Not any more**: nothing is told when the threshold is not reached (any more) as the member sees it, nor about a month before the last one, such as after an
  import. In a group a private income can make the part larger: then that member is not told what everybody else is.
- It opens the month of the plan (`budget_month`), which shows what held then. A budget for a number of days opens the month in which it was raised.

## Lock order

1. The row of the workspace, `for no key update` (`BudgetBook::takeTurn()`), before anything here is written. So there is one change at a
   time, and others can still record transactions.
2. Categories, projects and cost centers, `for key share`, through `EntryCategories` and `Dimensions`.
3. Rows of this module.

Alerts take no turn.
