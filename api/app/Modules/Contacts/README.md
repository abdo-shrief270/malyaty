# Contacts

Clients, vendors, employees and people in one list, and the dues between them and the workspace (WP-104). A core
module: always on. The endpoints are in `/contracts/openapi/contacts.yaml`. Everything here is shared by the whole
workspace: there are no private contacts or dues.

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
| The record changed | `Actions\ChangeModuleDue::handle($due, ['amount' => $money, 'due_on' => ...])` |
| It was voided, rejected or deleted, and back | `Actions\CancelModuleDue`, `Actions\ReopenModuleDue` |
| The dues of a record | `Due::query()->ofOrigin($invoice)` |

A due with an origin is not changed or deleted at `/dues` (`409 due_has_origin`): your endpoints do that. Only a loan and
a vendor's bill may have none, because a bill has no table of its own; members then change and delete it at `/dues`, and
what else belongs to it (its transaction) is not followed.

None of these checks a permission. All of them keep the rules below, write the activity log and raise the events. They
answer `422 validation_failed` on `amount` and `contact_id`, and `409 due_has_payments`: declare what your endpoint can
answer in your contract.

## Settling, for WP-108

`Actions\ChangeSettledAmount::handle($due, $money)` adds a payment; a negative amount takes one back. Call it in the
transaction that writes or deletes the `due_payments` row, before or after it. It locks the due, so two payments at once
never settle more than is owed. It refuses with `409 due_over_settled` (`details.remaining`), `409 due_cancelled` and
`422 due_currency_mismatch` (`details.currency`); no endpoint here answers these, so they go into your contract. The table
`dues` has a unique key `(id, workspace_id)` for the foreign key of `due_payments`.

When a payment is edited, call it **once with the difference**, and not at all when that is zero. Taking the old amount
back and adding the new one passes through statuses that never existed, and announces `due.settled` again.

`Events\DueSettledAmountChanged` tells the module that made the due about every payment, in the same transaction: use it
for a status you store yourself (`invoices.status`, `project_milestones.status`), which `due.settled` alone does not
keep right when a part is paid or a payment is taken back.

## Rules

- **Status.** `open`, `partial` and `settled` follow from `amount` and `settled_amount`; nobody sets them. `cancelled` is
  set and undone by a person or the owning module, only while nothing is settled. The database checks it too.
- **After the first payment** contact, direction and currency are fixed, the due is neither cancelled nor deleted, and
  the amount cannot go below what is settled.
- **Overdue** is never stored: `$due->isOverdue($today)` and `->overdue($today)`, with `ExchangeRates::today()`.
- **Events.** `Events\DueCreated` (`due.created`) and `Events\DueSettled` (`due.settled`), after the commit, with ids. An
  amount that is lowered to what was paid settles the due as well. A due can be settled more than once, when a payment
  was taken back in between.
- **Forecast and calendar.** `Support\UpcomingDues::between($from, $to)` gives `DueMovement`s: the day, the remaining
  Money (negative when it goes out), the title, the contact. Without a start it includes the overdue ones. Dues without a
  date are never in it. Ask `dues.view` before you show it.
- **Totals** in the base currency are converted at today's rates (`Support\BaseTotals`). A currency without a rate is left
  out and named, so a list never fails for want of a rate.

Who may do what: `contacts.*` for contacts, `dues.*` for dues and balances, both with `view`, `create`, `update`, `delete`
and `manage`. Without `manage`, `update` and `delete` reach what the member made.
