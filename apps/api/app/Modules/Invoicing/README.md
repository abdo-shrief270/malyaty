# Invoicing

Invoices to clients, as a PDF and by email (WP-204). No taxes and no e-invoicing. Contract:
`/packages/contracts/openapi/invoicing.yaml`. Requires `projects`; can be switched off, and then nothing of it is lost.

## The life of an invoice

```
draft --issue or send--> sent --paid in part--> partial --> paid
  |                        |  <----- payments taken back ------
delete                   void
```

- **A draft** owes nothing and has no number, unless somebody typed one. The milestones and the time on it are taken from the moment
  it is saved (`invoice_work`, kept unique by the database), so nothing gets on two invoices.
- **Issued**, it has its number and its day, and a due of the kind `invoice` (Contacts' `CreateModuleDue`). It never changes again.
  `sender` and `client` are copies of that moment; the logo is that of now.
- **`sent`, `partial` and `paid`** follow the due (`Actions\FollowDue`), wherever it is paid. No Action sets them by hand. Those entries
  in the log name nobody: the money can come from a private account.
- **`void`** ("cancelled" in every text) is refused while a payment stands. It keeps its number and names what was on it; that work is
  free again (`released_at`).
- `invoice.sent` says that one was issued, not that it was emailed. `last_sent_at` says that.

## Numbers

`invoice_settings.next_number` moves only when an invoice is issued, under the lock of that row and in the same transaction. So there
are no gaps and no number twice. A typed number moves it only when it is the next one; any other is skipped when its turn comes.
When a draft then gives such a number up (deleted, or another one or none typed), the counter goes back to it
(`InvoiceSettings::giveBack()`), under the same lock, and from there skips what is taken.

## Mail

`Actions\SendInvoice` counts the mail towards both limits (`config/invoicing.php`), issues a draft, notes who it went to, and queues
`Jobs\SendInvoiceMail` for after the commit. The count is in Redis: it is given back when the transaction is rolled back, also one
around the Action, so the chat can try a send. The job is encrypted. It sends nothing when the invoice was cancelled, when the
sender may not send it any more, or when it was sent to the same address again since (`mailed_to`): a mail that failed can be
tried again days later. It makes the PDF, and what it throws never repeats an address:
that would end in the log. An address the mailer would refuse is refused before the invoice is issued, that of the client
too. What somebody typed is escaped and never becomes a link. Neither the activity log nor any event
says where it went.

## PDF

`Support\InvoicePdf` makes the data and `resources/pdf/invoice.typ` the page; nothing is stored. `Support\Display` writes amounts and
days as the app does, and says the direction of typed lines and of the Latin parts in them: without it "+20 100 123" would be turned
around inside Arabic. No mark goes into the text for that or for breaking a long word, as whoever copies an IBAN would get it too. A
word of up to 64 characters stays in one piece, smaller when the page is too narrow for it; what is left of a longer one goes on
the next line. After a change look at the text too: `pdftotext invoice.pdf -`. To look
at a page, write `InvoicePdf::data()` to `data.json` beside a copy of the template and run
`typst compile --font-path resources/pdf/fonts main.typ page-{p}.png`.

A logo is an attachment of the settings row, so that it counts towards the storage and goes with the workspace. It is tried on a page
before it is taken: a broken picture would keep every PDF from being made.

## Lock order

That of Projects (its README), with the rows of this module in it: the turn of the dues, the invoice, the project (`for share`), its
milestones by id, the time entries, the settings, the due. `FollowDue` comes from a payment, which holds the turn and the due already.
`PayInvoice` locks nothing itself: accounts come before all of these. `Tests\BillingConcurrencyTest` proves it with two processes.
