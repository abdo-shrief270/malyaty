# Goals

What people save for (WP-206). Contract: `/packages/contracts/openapi/goals.yaml`. Shared by the whole workspace; can be switched off.

## For other modules

| Need | Use |
|---|---|
| Know that a goal was reached | the event `Events\GoalReached`. Every member with `goals.view` may be told |

Budgets asks `Support\PutAside`, through its `Support\SavingsSources`, what counts as savings of a month. Budgets is not in `requires`, because
goals work without it: this is a named exception to golden rule 5.

## Rules

- A contribution is a note and moves no balance. One that names a transaction counts while that is posted, and is not put aside again as
  savings when it is an expense: that counts in its own budget group.
- Everybody sees goals and contributions. So an account or a transaction has to be shared when it is chosen, also for its owner, with the same
  answer as for one that does not exist. When it is hidden later, others get null for it. The log never names the transaction.
- `Support\GoalBook::settle()` is the only place that sets `reached` and `active`. It raises the event on the way up. Bringing back an archived goal
  sets its status without an event.
- `Listeners\FollowTransaction` hears of every change of a posted transaction, also while the module is off. It refuses an amount below
  what was put aside from it, or another currency (`409 transaction_in_use`). Cancelling is allowed.
- Both sides of a transfer are the same money, so `GoalBook::asideFrom()` counts what was put aside from either.
- The contributions of a deleted goal stay in the table and count nowhere.

## Lock order

1. The account (`EntryAccounts`), when it is chosen for a goal.
2. The transaction with its account, and both sides of a transfer, by `TransactionBook::lock()`: so two goals which take from it add up one
   after the other.
3. The turn, `GoalBook::takeTurn()`: that of the dues in Contacts. Many transactions that are cancelled at once tell dues and goals in an
   order nobody chose, so there is one turn for both. `GoalBook::hold()` takes it.
4. The goal, `for no key update`; several by id. Then its contributions.

A change of a transaction comes with 1 and 2 and the balances held already. After a goal lock no account and no transaction.
