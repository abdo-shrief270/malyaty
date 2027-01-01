# Transactions

Income, expenses and transfers, their workflow, bulk changes and templates (WP-106). A core module: always on. The
endpoints and the error codes are described in `/packages/contracts/openapi/transactions.yaml`, the workflow in
`docs/01-architecture.md` §5.

What other modules use:

| Need | Use |
|---|---|
| To read transactions | `Transaction::query()->visibleTo($user)->posted()`, always both for a sum. A report over lines joins the transaction and reads that through `visibleTo`: a line has no visibility of its own. Sum `base_amount`, by `type`; leave out `transfer` for income and expense |
| To record one | `Actions\CreateTransaction` or `Actions\CreateTransfer`, never the model. With `source`, `source_ref`, `status` (`draft` for anything AI produced), `expense_claim_id`, `scheduled_occurrence_id` and `meta`. The last three can be set later with `UpdateTransaction`, and taken off with null. They check no permission, but only what the acting member may see can be named |
| To record from a job | The same Actions. Nobody acts there, so only shared accounts are within reach. `Support\OnBehalfOf::run($userId, fn () => ...)` records for a member, also in their private account. Throws `NotAMember` when they are no active member any more |
| To change one | `Actions\UpdateTransaction`, `PostTransaction`, `SubmitTransaction`, `VoidTransaction`, `DeleteTransaction`. One side of a transfer stands for both. They read and lock the row themselves, so what you pass may be stale |
| To record or change several as one | `Support\TransactionBook::together(fn () => ...)` around the calls: all or nothing, each balance is locked once, in one order, and a row is read once. Do not read a balance inside. Savepoints of your own in it (`DB::transaction` with a catch) are fine: what they take back is forgotten here too |
| A transaction id from a client | `Support\EntryTransactions::one($id)` inside the transaction that writes your row. Until you commit nobody changes, voids or deletes it. Look at its status and type yourself |
| A `transaction_id` column | `foreign(['transaction_id', 'workspace_id'])->references(['id', 'workspace_id'])->on('transactions')` |
| "This one must stay as it is" | `Support\TransactionHolds::register('<module>', fn (array $ids): array => [$id => new TransactionHold($message, allows: [...])])` in your `boot()`. Refused with `409 transaction_in_use` and your message, and clients see it in `can` and `in_use_by` before they try. Your own calls pass `by: '<module>'` |
| "This has to be approved first" | A `Support\PostingRule`, registered in `Support\PostingRules`. It turns what would be posted into `pending`, and refuses changes of what a posted one counts for. Look at the `status` of what CreateTransaction and PostTransaction give you. See "Approvals" |
| Projects, departments, cost centers, branches | `Support\Dimensions::register('project_id', ...)`. Until then a value for the field is refused. The columns are there and have no foreign key yet: your migration adds it, with an index |
| To keep a sum of your own right | Listen to `Events\TransactionEffectChanged`, see below |
| To react to a posted or voided one | `Events\TransactionPosted` and `TransactionVoided` (`transaction.posted`, `transaction.voided`): after the commit, with ids only. Listeners may be queued |
| To record thousands at once | In batches, each a `together()` of its own, and `analyze` the tables `transactions`, `transaction_lines` and `taggables` after the last, so that PostgreSQL has fresh statistics |
| To add up many joined rows | `Support\ManyRows::read(fn () => ...)`: it stays fast with old statistics and row-level security. `GET /transactions` runs in it |
| To show what one is worth | `$transaction->worthFor($user)`, null when only somebody else may know. See "Visibility" |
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

Inside `together()` the rows that are locked are remembered until something changes them, so a second change of one does
not read it again. Only copies are given away. A module that changed the table past the book would break this; none does.

Text is checked by `EntryInput` for clients. What a job sends is cut at the length of the column (`description`, the notes of
lines, the reason of a void); a `source_ref` that is too long is an error.

Hiding an account takes its row `for update` first and then its transactions, so it either waits for an entry or is seen
by it. Anything you lock yourself comes before step 1 or after step 4, and never both ways.

## Approvals

A `PostingRule` is asked whenever something is about to count: for a new transaction, for a draft and for a pending one that
somebody posts, and for a posted one whose `Effect` a change alters.

- Held back while it is being recorded or posted: the transaction is stored as `pending`, `heldBack()` is called and the
  request ends well. A row recorded or submitted as pending has never been asked about, so `heldBack()` is called when
  somebody posts it, and again each time somebody tries: it makes its row if there is none.
- Held back while a posted one is changed: `409 transaction_needs_approval`, and nothing has changed.
- The module of the rule passes `by: '<module>'` when it posts or changes what it let through.
- A bulk change answers the same for each id: `post` leaves them pending, other changes are refused.
- A `TransactionHold` that does not allow `POST` is asked first and answers with its own 409.

## `TransactionEffectChanged`

Raised inside the database transaction whenever what is counted changes: posted, a posted one edited, voided. It has the
transaction and an `Effect` before and after (null when it does not count): account, signed change, base amount, day,
contact, branch and lines. The balances are moved already. A listener

- must not be queued, and works only on its own tables
- undoes everything when it throws; an `ApiException` reaches the client
- must not lock an account, a category or a contact: those come earlier in the order
- should not record or change another transaction: its account would be locked after these. Do that in the Action that
  starts it all, inside `together()`
- gets private ones too. What it stores for others to see has to leave them out, and the base amount of a transfer as well
  unless `worthFor()` gives it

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
- What such a transfer is worth in the base currency often comes from its other side. Who does not see that side gets null
  for `base_amount` and `fx_rate`, also of the lines, and the activity log leaves both out.
- A transfer whose sides are not for the same people is not turned around, in whole or in part: each side keeps its files,
  tags and history, and an account that changed sides would show those of the private one.
- Never write an id, name or account of the other side of a transfer where the readers of this side see it.
- What holds a transaction (`in_use_by`) is said only of the sides the reader sees.
- The activity log has an entry for each change, private ones for the owner alone. The tags of one that is being shared are
  changed, and written down, while it is still private. For an account that is hidden or shared
  the entry of the account stands for all.

## Amounts

- `amount` is above zero and `direction` says where it went; `signedAmount()` is the change of the balance.
- `fx_rate` is for show. `base_amount` comes from the exact rate, and `Support\BaseAmounts` follows the README of Currency:
  the rate stays when only the amount changes, and is looked up again for another day.
- One that nobody typed is looked up again when a draft or a pending transaction is posted, and when a client sends
  `fx_typed: null`. Posting keeps the saved one when there is none.
- A rate somebody typed is kept as typed (`fx_typed`, `fx_typed_per`) and used again on every change until it is taken off.
- Both sides of a transfer have one `base_amount`: that of the side in the base currency, else of the outgoing one. The
  `fx_rate` of the other side is the proportion of the two amounts, or the one of the day when the worth rounds to zero.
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

## Not here

- `source: api` is never set yet: what comes in with a token of the public API is `manual` until WP-507.
