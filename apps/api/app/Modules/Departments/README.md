# Departments

Departments of a company and their parts (WP-207): who the money was spent for. Contract: `/packages/contracts/openapi/departments.yaml`.
Only in workspaces of the type `business`, where it is on at the start. Shared by the whole workspace.

## For other modules

| Need | Use |
|---|---|
| Keep a `department_id` | `Support\EntryDepartments`, inside the transaction that writes the row, and a check in `Actions\DeleteDepartment`, so that one in use is not deleted |
| Expenses by department | `Support\DepartmentSpending`, which reads through `PostedLines` of Reports |

`department_id` of a line is this module's: it registers in `Support\Dimensions` of Transactions.

## Rules

- **Two levels**, as categories: a part has no parts. `Support\DepartmentTree` lets changes take turns, so that two at once cannot make a
  third.
- **Each line counts once.** `own_amount` is what was recorded for the department itself, `amount` is that with its parts. Adding up
  `own_amount` and `without` gives `total`; adding up `amount` would count the parts twice.
- Only expenses are added up. Money that only changes hands is in no number.
- `filter[department_id]` of the transactions finds the department itself, without its parts.
- Archiving one archives its parts, so it takes the right to change each of them (`can.archive`), as in Categories. Bringing it back brings back only itself. An archived one takes nothing new, and is in the summary while
  it has something in the period.
- `409 department_in_use` counts every line, also of private entries, and says no more than that.

## Lock order

The turn of the tree comes first, and only changes of departments take it. An entry locks accounts, transactions and categories, then the
department `for key share`. Deleting takes the row `for update` and waits for nothing after that.
