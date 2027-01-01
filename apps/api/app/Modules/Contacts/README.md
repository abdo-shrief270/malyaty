# Contacts

Clients, vendors, employees and people in one list, the dues between them and the workspace (WP-104), and what is paid
of these (WP-108). A core module: always on. The endpoints are in `/packages/contracts/openapi/contacts.yaml`. Contacts and dues
are shared by the whole workspace. Only the transaction that pays a due can be private.

## Contacts, for a module that points at one

| Need | Use |
|---|---|
| A `contact_id` column | A ULID with a foreign key `(contact_id, workspace_id)` to `contacts (id, workspace_id)`, no `onDelete` |
| A contact id from a client | `Support\EntryContacts`, inside the transaction that writes your row: `one($id, 'contact_id', current: $row->contact_id)`, or `many(['shares.0.contact_id' => $id, ...], $currentIds)`. Unknown or archived answers `422` on the field; an archived contact the row has already may stay. Nobody deletes it before you commit. It does not look at roles: check `is_vendor` and the others yourself |
| "Is it in use?" | `Support\ContactUsage::register('<module>', fn (string $contactId): bool => ...)` in the `boot()` of your service provider. **Needed also with a foreign key:** a contact is soft-deleted, which no foreign key stops. Count every row, private ones too. A contact in use answers `409 contact_in_use`; people archive it instead |
| Make or change a contact from code (an import) | `Actions\SaveContact::handle(null, ['name' => ..., 'is_client' => true])`. It checks no permission |
| What is open with a contact | `$contact->openBalance()`: `receivable` and `payable`, one Money for each currency. For a list call `Support\ContactBalances::load($query)` first |

Contacts are personal data of people who do not use the app. The activity log gets their name and which other fields
changed, never a value. A query with their data goes through `Support\PrivateQuery`, because the message of a failed
query repeats its values and ends in the error log. Do the same where you search or store them, and do not log them.

## Dues, for the module that makes a kind of them

`POST /dues` makes kind `other` only. The other kinds are made by the module of docs/01-architecture.md §6, which writes
through these Actions and never to the table:

| Need | Use |
|---|---|
| Something is owed | `Actions\CreateModuleDue::handle(Due::INVOICE, $invoice, contactId: ..., direction: Due::RECEIVABLE, title: ..., amount: $money, dueOn: ...)`. Your record needs an alias in the morph map. Hold your record's row while you call it: nothing here stops it from making its due twice |
| The record changed | `Actions\ChangeModuleDue::handle($due, ['amount' => $money, 'due_on' => ...])`. See the lock order below |
| It was voided, rejected or deleted, and back | `Actions\CancelModuleDue`, `Actions\ReopenModuleDue` |
| The dues of a record | `Due::query()->ofOrigin($invoice)` |

A due with an origin is not changed or deleted at `/dues` (`409 due_has_origin`): your endpoints do that. Only a loan and
a vendor's bill may have none, because a bill has no table of its own; members then change and delete it at `/dues`. What
else belongs to it (its transaction) is not followed, so your module says while it may not be deleted: `Support\DueHolds`
in `boot()`. That answers `409 due_in_use` with your sentence, and `can.delete: false`.

None of these checks a permission. All of them keep the rules below, write the activity log and raise the events. They
answer `422 validation_failed` on `amount` and `contact_id`, and `409 due_has_payments`: declare what your endpoint can
answer in your contract.

## Paying a due

A payment ties a transaction to a due (`due_payments`). A transaction can pay several dues, each of them once, and never
more than its own amount together; one in another currency than the due pays that due alone.

| Need | Use |
|---|---|
| Pay a due with money that moves now (a bill, a claim) | `Actions\RecordDuePayment::handle($due, ['account_id' => ..., 'occurred_on' => ...])`: all that is left, or `amount`. It records the income or the expense with the contact of the due |
| Pay it with a transaction that is there (an import, a bank's message) | `Actions\LinkDuePayment::handle($due, $transactionId, $amount)`. The acting member has to see the transaction. It gets the contact of the due, and its only line the project, when it has none and the member may change it. Without an amount: the smaller of what is left of the two, in one currency |
| It was the wrong due | `Actions\RemoveDuePayment::handle($due, $paymentId)`. The transaction stays as it is, in the balance too, without the category that linking gave it (`due_payments.gave_category`), if the acting member sees it |
| The payments of a due | `$due->payments()`, with `$due->waiting()` and `$due->unpaid()`. Somebody who does not see the transaction of one is not told which it is, its account, or who made it: `Http\Resources\DuePaymentResource`. Amount, day, status and `created_at` are for everybody who sees the due |
| A category for payments nobody chose one for (money that comes back is no income) | `Support\PaymentCategories::register(Due::LOAN, Due::RECEIVABLE, $systemKey)` in `boot()`. A linked transaction gets it when its only line has none and all of it pays the due |
| A status of your own (`invoices.status`) | Listen to `Events\DueSettledAmountChanged`: every change of what is settled, in the same database transaction. `due.settled` alone says nothing of a part, or of a payment that is taken back |

None of them checks a permission. Look at the `status` of the transaction afterwards: a rule can hold it back.

- **Only a posted payment counts.** A draft or a pending one is `waiting`: the due stays open, but nobody else can pay that
  part, and the due keeps its contact, direction and currency and is neither cancelled nor deleted. A void one is history.
- **One way into `settled_amount`.** `Support\DuePayments::count()` adds up the posted payments under the lock of the due
  and calls `Actions\ChangeSettledAmount` once with the difference, so `due.settled` is announced once for each time it
  gets there. It runs when a payment is made or taken off, and on `TransactionEffectChanged` for whatever posts or voids a
  transaction, one or many at once. Never call `ChangeSettledAmount` for a due that has payments here: the next count
  would take it back.
- **The transaction keeps** type, account, amount, currency and contact while it pays a due (`409 transaction_in_use`,
  module `contacts`). Day, rate, words, categories and tags may change. It can be voided, and a draft be deleted, which
  takes the payment along.
- **A transaction that makes a debt pays none.** The module that keeps one (the money of a loan, an expense that is split)
  listens to `eloquent.creating: DuePayment` and refuses it with `409 transaction_in_use`.
- **The activity log does not say who paid from a private account.** The payment, the change of the due that follows when it
  is posted or voided, and taking it off have no actor when the owner of a private transaction does it. Somebody else who
  takes it off is named. A listener to `DueSettledAmountChanged` that writes an entry of its own must not name the acting
  member either. A due whose money moved in somebody's private account is changed, cancelled and deleted without an actor,
  whoever does it: the module of its kind says which with `Support\PrivateMoney::register(Due::LOAN, fn (Due $due) => ...)`
  in `boot()`. Your own module says so when it makes, changes or cancels a due because of a private transaction:
  `withoutActor: true`.
- **A due is owed from the day it was written down**, unless the module of its kind says another with `Support\DueStarts`: a loan from the day
  its money moved, for those who see that money. The net worth asks it.

### Lock order

Everybody takes locks in this order, and skips what they do not need:

1. accounts (`EntryAccounts`), then transactions, then the contact, categories and tags a transaction gets
2. rows of `due_payments`
3. the balances, at the end of the outermost `TransactionBook::together()`
4. the turn of the dues: `Support\DueBook::takeTurn()`, one advisory lock for each workspace until the commit
5. the dues, `for no key update`, by id; then the contact a changed due gets
6. the record of the module that made the due, in `DueSettledAmountChanged`

Why the turn: a bulk void tells its dues one transaction at a time, in an order nobody chose, and two of those with the
same dues would wait for each other. It is why everything that changes a due goes through `DueBook`.

Deleting a due is the exception. It needs `for update`, which the foreign key of a payment that is being written and the
upload of a file hold off, and whoever pays may still wait for a balance and then for the turn. So `DueBook::lockToDelete()`
takes the turn and does not wait for the due: `409 due_busy`. Everything else that has the turn locks dues with
`for no key update`, which a payment that is being written does not hold off. Never take `for update` on a due with the turn.

What follows from it for you:

- A due is read **without** a lock before its payment is recorded, and looked at again when it is locked. If it is no
  longer the one that was read: `409 due_changed`, `due_over_settled` or `due_cancelled`, and nothing is recorded.
- After you have changed or paid a due, lock no account or transaction in the same database transaction. So pay **one**
  due in each, and not inside your own `together()`.
- Your own record comes **last**, because a member can pay your due at `/dues` at any time, and your listener then locks
  the record while the due is locked. So do not lock it before you pay the due: decide about it in the listener, or
  afterwards. Where you change the due because the record changed (`ChangeModuleDue`, `CancelModuleDue`), call `takeTurn()`
  before you lock the record. Making a due needs nothing of this: nobody can pay it yet.

## Rules

- **Status.** `open`, `partial` and `settled` follow from `amount` and `settled_amount`; nobody sets them. `cancelled` is
  set and undone by a person or the owning module, only while nothing is settled. The database checks it too.
- **After the first payment**, also one that waits, contact, direction and currency are fixed, the due is neither cancelled
  nor deleted, and the amount cannot go below what is paid and waiting together.
- **Overdue** is never stored: `$due->isOverdue($today)` and `->overdue($today)`, with `ExchangeRates::today()`.
- **Events.** `Events\DueCreated` (`due.created`) and `Events\DueSettled` (`due.settled`), after the commit, with ids. An
  amount that is lowered to what was paid settles the due as well. A due can be settled more than once, when a payment
  was taken back in between.
- **Forecast and calendar.** `Support\UpcomingDues::between($from, $to)` gives `DueMovement`s: the day, what is still to
  be paid (negative when it goes out), the title, the contact. Without a start it includes the overdue ones. Dues
  without a date are never in it. Ask `dues.view` before you show it. A payment that waits is taken off, because it is a
  draft or pending transaction with a day of its own: a forecast adds those from Transactions, and nothing is counted
  twice.
- **Totals** in the base currency are converted at today's rates (`Support\BaseTotals`). A currency without a rate is left
  out and named, so a list never fails for want of a rate.

Who may do what: `contacts.*` for contacts, `dues.*` for dues and balances, both with `view`, `create`, `update`, `delete`
and `manage`. Without `manage`, `update` and `delete` reach what the member made. Paying a due takes `update` for it and
`transactions.create`, linking also `transactions.view`. Taking a payment off
takes `update` for the due or for the transaction, which cannot be changed while the payment is there.
