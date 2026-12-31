# Projects

Work for clients and its milestones (WP-204). Contract: `/packages/contracts/openapi/projects.yaml`. Shared by the whole
workspace; can be switched off.

## For other modules

| Need | Use |
|---|---|
| A `project_id` a client sent | `Support\EntryProjects::one($id)` or `many()`, inside the transaction that writes the row. It answers `422` for one that is not there, and holds the project against being deleted |
| A project that is billed | `Support\MilestoneBilling::project($id)`: also keeps its client and currency until the transaction ends |
| Say that you use a project | `Support\ProjectUsage::register('<module>', fn (string $id): bool => ...)`, with `isBilling: true` when your records are made of its client and currency. You must: a project is soft-deleted, so a foreign key stops nothing |
| Milestones on an invoice | `Support\MilestoneBilling`: `hold()`, `invoice()`, `release()`, `settle()`. Only invoicing calls it. `hold()` asks for `update` on the project: an invoice cancels what is owed for a milestone by itself |
| Time and invoices together | `Support\BillableWork`. Time tracking gives it a `TimeSource`, invoicing an `InvoiceSource`, and neither knows the other |
| What a quantity of work costs | `Support\WorkPrice`: minutes as hours, and quantity times price, without floats |

`transaction_lines.project_id` and `dues.project_id` point at projects. The first one is resolved by `EntryProjects` through
Transactions' `Dimensions`; while the module is off no new one is taken, and those that are there stay.

## Milestones

```
planned --due--> due --paid--> paid          its own due (kind `milestone`)
   |  <--undo--   |
   +---issue------+--> invoiced --paid--> paid          the due of the invoice; its own one is cancelled
   <----void------+
```

- A payment taken back leads from `paid` to where it came from.
- `due_id` stays while an invoice has the milestone, so that cancelling the invoice can reopen that due. `ownDue()` is the one
  that counts. Without a `due_id` it goes back to `planned`.
- One with a payment, also a waiting one, goes on no invoice (`409 milestone_has_payments`).
- On a draft invoice its amount stays (`409 milestone_on_invoice`): the draft was written with it.
- The status is never set by a client. It follows `DueSettledAmountChanged`, wherever the payment was made.

## Numbers

- `Support\ProjectNumbers`: what the client was asked for and paid, from the dues of the project in its currency. The same for all.
- `Support\Profitability`: posted lines with the project, in the base currency, through Reports' `PostedLines` and so `visibleTo`.
  Each member gets their own.

## Lock order

It is that of Contacts (its README), with these rows in it:

1. `DueBook::takeTurn()`, before any row below, wherever a due can be changed (`Support\MilestoneBook` does it).
2. The invoice, in Invoicing.
3. The project: `for share` to bill something, `for key share` for a row that only points at it (that one may also come before
   the turn, as a transaction does it). Changing a project takes it `for no key update`, deleting one `for update`; neither
   takes the turn or waits for anything but the contact and its planned milestones.
4. Milestones, by id. 5. Time entries. 6. The settings of invoices. 7. Dues.

The listener of a payment comes from the other end: it holds the due, and then locks the milestone. Both hold the turn, so they
never meet.
