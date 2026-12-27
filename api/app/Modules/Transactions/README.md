# Transactions

Income, expenses and transfers, their workflow, bulk changes and templates (WP-106). A core module: always on. The
endpoints and the error codes are described in `/contracts/openapi/transactions.yaml`, the workflow in
`docs/01-architecture.md` §5.

What other modules use:

| Need | Use |
|---|---|
| To read transactions | `Transaction::query()->visibleTo($user)->posted()`, always both for a sum. A report over lines joins the transaction and reads that through `visibleTo`: a line has no visibility of its own. Sum `base_amount`, by `type`; leave out `transfer` for income and expense |
| To record one | `Actions\CreateTransaction` or `Actions\CreateTransfer`, never the model. With `source`, `source_ref`, `status` (`draft` for anything AI produced) and `meta`. They check no permission, but only what the acting member may see can be named |
| To record from a job | The same Actions. Nobody acts there, so only shared accounts are within reach. `Support\OnBehalfOf::run($userId, fn () => ...)` records for a member, also in their private account |
| To change one | `Actions\UpdateTransaction`, `PostTransaction`, `SubmitTransaction`, `VoidTransaction`, `DeleteTransaction`. One side of a transfer stands for both. They read and lock the row themselves, so what you pass may be stale |
| To record or change several as one | `Support\TransactionBook::together(fn () => ...)` around the calls: all or nothing, and each balance is locked once, in one order. Do not read a balance inside |
| A transaction id from a client | `Support\EntryTransactions::one($id)` inside the transaction that writes your row. Until you commit nobody changes, voids or deletes it. Look at its status and type yourself |
| A `transaction_id` column | `foreign(['transaction_id', 'workspace_id'])->references(['id', 'workspace_id'])->on('transactions')` |
| "This one must stay as it is" | `Support\TransactionHolds::register('<module>', fn (array $ids): array => [$id => new TransactionHold($message, allows: [...])])` in your `boot()`. Refused with `409 transaction_in_use` and your message, and clients see it in `can` and `in_use_by` before they try. Your own calls pass `by: '<module>'` |
| "This has to be approved first" | A `Support\PostingRule`, registered in `Support\PostingRules`. It turns what would be posted into `pending`. Look at the `status` of what CreateTransaction gives you |
| Projects, departments, cost centers, branches | `Support\Dimensions::register('project_id', ...)`. Until then a value for the field is refused. The columns are there and have no foreign key yet: your migration adds it, with an index |
| To keep a sum of your own right | Listen to `Events\TransactionEffectChanged`, see below |
| To react to a posted or voided one | `Events\TransactionPosted` and `TransactionVoided` (`transaction.posted`, `transaction.voided`): after the commit, with ids only. Listeners may be queued |
| To find a duplicate | `Support\Fingerprint::of($accountId, $day, $signedChange, $description)` against the `fingerprint` column, through `visibleTo` |
| Tests | `Testing\Transactions::expense($workspace, $account, 4500, [...], as: $member)`, `income`, `transfer`, and `assertBalanced($workspace)` at the end |

## Writing

`Support\TransactionBook` is the only place that writes the tables. The Actions say what changes, `Support\EntryAssembler`
which fields fit together (for API and jobs alike), `Support\EntryInput` what a client may send.

Lock order, for every change:

1. the accounts the rows are in, `for key share`: nobody hides, archives or deletes one meanwhile
2. the rows, by id, `for update`; both sides of a transfer
3. what the change names newly: accounts, categories, contact, dimensions, tags
4. the balances, once for everything, at the end of the outermost `together()`

Hiding an account takes its row `for update` first and then its transactions, so it either waits for an entry or is seen
by it. Anything you lock yourself comes before step 1 or after step 4, and never both ways.

## `TransactionEffectChanged`

Raised inside the database transaction whenever what is counted changes: posted, a posted one edited, voided. It has the
transaction and an `Effect` before and after (null when it does not count): account, signed change, base amount, day,
contact, branch and lines. The balances are moved already. A listener

- must not be queued, and works only on its own tables
- undoes everything when it throws; an `ApiException` reaches the client
- must not lock an account, a category or a contact: those come earlier in the order
- should not record or change another transaction: its account would be locked after these. Do that in the Action that
  starts it all, inside `together()`
- gets private ones too. What it stores for others to see has to leave them out

An account that is hidden or shared changes no effect. If your sums are per member, also listen to
`AccountVisibilityChanged`.

## Visibility

- A transaction is private exactly when its account is, and then belongs to the owner of the account, whoever recorded it.
  `Support\AccountVisibility` is the one place with that rule, and the one to change if it is ever loosened.
- Hiding or sharing an account changes all its transactions with it (`Actions\FollowAccountVisibility`), other members'
  included. Shared templates forget an account that is hidden.
- Reads go by the `visibility` and `owner_user_id` of the row, never by those of the account.
- A shared transaction can be moved to a private account only by the member who recorded it.
- A transfer between a shared and a private account: the others see their side, with `counterpart.is_hidden`, and cannot
  change it. If its sides belong to two different members, nobody can until one account is shared.
- Never write an id, name or account of the other side of a transfer where the readers of this side see it.
- The activity log has an entry for each change, private ones for the owner alone. For an account that is hidden or shared
  the entry of the account stands for all.

## Amounts

- `amount` is above zero and `direction` says where it went; `signedAmount()` is the change of the balance.
- `fx_rate` is for show. `base_amount` comes from the exact rate, and `Support\BaseAmounts` follows the README of Currency:
  the rate stays when only the amount changes, and is looked up again for another day.
- A rate somebody typed is kept as typed (`fx_typed`, `fx_typed_per`) and used again on every change until it is taken off.
- Both sides of a transfer have one `base_amount`: that of the side in the base currency, else of the outgoing one.
- Lines add up to the transaction in both currencies, to the last minor unit.

## Balances

A balance is the opening balance plus the posted transactions. `transactions:check-balances` compares them every night,
workspace by workspace. What is off goes to the log as an error (ids and the difference, no names) and makes the command
fail. `--repair` moves the balances to the sum, `--workspace=<id>` limits it.

## Who may do what

`transactions.view` reads, `transactions.create` records in any account the member sees and makes templates,
`transactions.update` (with submitting and posting) and `transactions.delete` (with voiding) reach what the member
recorded, with `transactions.manage` every shared one. A private one is its owner's alone. What a job recorded for nobody
is for `transactions.manage`.
