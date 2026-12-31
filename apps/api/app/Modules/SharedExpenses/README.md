# SharedExpenses

An expense that was paid for several people, and what each of them owes (WP-203). An optional module (`shared_expenses`) for
personal workspaces, on top of PeopleLedger. The endpoints are in `/packages/contracts/openapi/shared_expenses.yaml`.

| Table | What it says |
|---|---|
| `shared_expenses` | One for each split expense. Total, account, day and who may see it are those of the transaction. `own_amount` and `category_id` are what its own line says; the category is also kept while the own part is zero |
| `shared_expense_shares` | The parts in the order they were sent, with the due of each contact. The own part has no contact and no due |

## Rules

- **Only the own part is spending.** The expense keeps its amount. It has a line for the own part and one in `paid_for_others`,
  a category that does not count (README of Categories). What the others pay back goes to PeopleLedger's "paid back to me".
  Without an own part there is only the second line, because a line is more than zero. Its note and project go with the own
  part, or with the only line there is.
- **The parts add up** to the last minor unit: `Support\Division`, by the largest remainder, ties in the order they were sent.
- **Seen by whoever sees the transaction**, through `visibleTo()` and the policy. The model has no visibility of its own and
  asks the transaction each time, so it follows an account that is hidden or shared. The dues are everybody's: they tell a
  name, a part, a title and a day, `origin_id` leads nowhere, and the log does not say who made them.
- **The expense stays as it is split**, also while the module is off (`Listeners\KeepExpenseSplit`): not cancelled, and every
  change of its lines is compared with the split. So an Action writes the split first and the lines after it.
- It pays no due, and an expense that pays one is not split: one expense does not count for two debts.
- A contact who stays keeps the due. One who is taken off has it cancelled, and that needs that nothing is paid.

## Order of locks

The account and the transaction (`TransactionBook::lock()`) come first, and everybody who makes, changes or removes a split
takes them, so a split needs no lock of its own: read it again after them. Then contacts and category (`Support\Named`), the
lines, and after `together()` the dues (`Support\ShareBook`). The system category is made before all of it.
