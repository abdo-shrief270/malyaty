# Goals

What people save for (WP-206). Contract: `/packages/contracts/openapi/goals.yaml`. Shared by the whole workspace; can be switched off.

## For other modules

| Need | Use |
|---|---|
| Know that a goal was reached | the event `Events\GoalReached`. Every member with `goals.view` may be told |

Budgets asks `Support\PutAside`, through its `SavingsSources`, what counts as savings of a month. Neither module needs the other.

## Rules

- A contribution is a note and moves no balance. One that names a transaction counts while that is posted, and is not put aside again as
  savings when it is an expense: that counts in its own budget group.
- Everybody sees goals and contributions. So an account or a transaction has to be shared when it is chosen, also for its owner, with the same
  answer as for one that does not exist. When it is hidden later, others get null for it. The log never names the transaction.
- `Support\GoalBook::settle()` is the only place that sets `reached` and `active`. It raises the event on the way up. Bringing back an archived goal
  sets its status without an event.
- `Listeners\FollowTransaction` hears of every change of a posted transaction, also while the module is off. It refuses an amount below
  what was put aside from it, or another currency (`409 transaction_in_use`). Cancelling is allowed.
- The contributions of a deleted goal stay in the table and count nowhere.

## Lock order

1. The account (`EntryAccounts`), when it is chosen for a goal.
2. The transaction: `for key share` by `EntryTransactions`, then `for no key update`, so that two goals which take from it add up one
   after the other.
3. The goal, `for no key update`; several by id. Then its contributions.

A change of a transaction comes with 1 and 2 held already.
