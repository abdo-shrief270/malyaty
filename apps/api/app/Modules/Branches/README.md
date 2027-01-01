# Branches

Branches of a company (WP-207): what came in and went out in each, and its accounts. Contract: `/packages/contracts/openapi/branches.yaml`.
Only in workspaces of the type `business`; off at the start. Shared by the whole workspace.

## For other modules

| Need | Use |
|---|---|
| Keep a `branch_id` | `Support\EntryBranches`, inside the transaction that writes the row, and a check in `Actions\DeleteBranch`, so that one in use is not deleted |
| Income and expenses by branch | `Support\BranchFlows`, which reads through `PostedLines` of Reports |

`branch_id` of a transaction and of an account are this module's: it registers in `Support\Dimensions` of Transactions.

## Rules

- **A branch is on the whole entry**, not on its lines. Both sides of a transfer carry the same one, and a transfer is neither in nor out.
- **The API fills in nothing.** An app proposes the branch of the account. Imports, jobs and invoices record none.
- An account has one branch or none. Only `PUT /branches/{id}/accounts` says so, and takes it out of its old branch. What was recorded stays
  where it was.
- **A private account is its owner's to see.** Others do not get it in the list, cannot name it, and leave it in the branch when they send
  the others. The change is logged on the account (`account.branch_changed`), whose log follows its visibility, and not on the branch.
- `409 branch_in_use` counts everything, also what is private, and says no more than that.
- An archived branch takes nothing new, and is in the summary while it has something in the period.

## Lock order

1. Accounts, then transactions, as `TransactionBook` of Transactions does.
2. The branch `for key share`. Changing it takes `for no key update`, which a key share does not wait for: so `SetBranchAccounts` takes that
   first and the accounts after it, and two lists for one branch take turns. Deleting it takes the row `for update`, and waits for nothing after that.
