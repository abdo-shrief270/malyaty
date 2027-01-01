# CreditCards

What the bank agreed on for a credit card, its statements, what is still to pay, and what the bank adds (WP-301). The endpoints are in
`/packages/contracts/openapi/credit_cards.yaml`. Module `credit_cards`, not core: it is switched on with the first shared account of the type `credit_card`. A workspace
that had one before finds it in Features: there is no clean way to switch a module on from a migration. A private card switches nothing on, because that would
tell the others.

A card **is** an account. A purchase is an expense on it, paying it is a transfer to it, and instalments are scheduled items of the kind `card_installment`. Here are
only its settings (`credit_cards`), the days of its statements (`card_statements`) and a log of rewards (`card_rewards`).

## Rules

- **The card follows its account.** No row here says whose it is. Every way in goes through `Support\Cards`, which asks `Account::visibleTo`; so a card is private,
  shared and archived with its account at the same moment. Deleting the account deletes the rows, and its currency cannot change while there are any.
- **A statement has days, and no amounts.** `Support\StatementState` reads them from the posted transactions each time:
  - *balance*: what the card owed at the end of the statement day. What was left over from before is in it.
  - *paid*: everything that came in after that day, up to the balance. Since a balance includes the ones before it, money always pays the oldest statement first, and
    nothing has to be shared out: a payment of 100 after two statements of 100 and 150 pays the first one, and leaves 50 of the second.
  - *status* follows from both and the day to pay. `overdue` is one that is over without even the least paid.
- **Late entries.** What is recorded, changed or voided on a closed day changes the statement as long as it is not paid. Once it is paid, its balance is remembered
  (`settled_balance_amount`) and stays: what comes later for its days is in the next balance, because that one counts everything up to its own day. So nothing is lost and nothing
  is counted twice. When the payment is taken back, the memory goes too, and the statement says what the transactions say. The same when a payment goes that was there before its day
  (`settled_came_in_amount`): that one had paid an older statement, whose money this balance would have to say again. `StatementTest` compares all of this with a slow
  recount.
- **Who remembers.** `Jobs\RememberPaid`, after the commit of whatever put money on the card or took it off, and the daily job. Until then the statement is paid all the same, only
  not fixed yet.
- **The daily job** (`cards:close`, hourly, for the workspaces where it is `credit_cards.hour`) closes on the statement day itself. That day still counts while it lasts, because the balance is
  read and not stored. It catches up on missed days. An archived card is left out until it is back.
- **The last day of a short month** stands for a day it does not have (`Support\CardDays`). Other days count from the next statement on, so there is neither a gap nor a day in two
  statements. Another day to pay or another least changes the last statement too while it is not paid, because it can be a correction; the ones before it stay.
- **One reading, one moment.** `Support\CardLedger` gets the balance and the days in one query. Everything about a card comes from it.
- **Suggestions are never recorded by themselves.** For the last statement whose day to pay has passed: the late fee, and a month of interest on what was left on that day. The
  yearly fee in its month. The transaction that is recorded says for what it is (`source_ref`: `card:<kind>:<statement>`, or `card:annual_fee:<account>:<year>`), so each is offered once, and again
  when it is voided.
- **A suggestion cannot be put away here.** The web remembers a "no" on the device only. It goes when it is recorded, or when the next statement is over (the yearly fee: when its month is).
- **The cash advance fee is only kept to look up.** So is the rate of a card that gives points.

## Locks

Whoever writes a row here holds the account first (`Support\CardBook::hold`, `for no key update`) and holds only one in a transaction. Moving the balance takes the same lock, so a
payment and a closing wait for each other. A listener writes nothing: in a bulk action it would hold accounts in an order of its own. A system category that may be missing is made
before the account is held. `Tests/ConcurrencyTest.php` tries this with real processes.

## For other modules

| Need | Use |
|---|---|
| Cards with what is to pay and by when | `Support\Cards::visibleTo($userId)`: for each `toPay()` (`left`, `minimum`, `statement->due_on`), `overdue()`, `used()`, `available()`, `openFrom`, `closesOn` |
| What is owed on cards (net worth) | the balances of the accounts. What instalments still keep: `Scheduled\Support\OpenDebt` |
| Tell somebody | `Events\CardStatementClosed` and `Events\CardPaymentDue` (three days before), once for each statement, after the commit, with ids. Each says who may be told. Nobody listens yet |

## In the forecast

`Contributors\StatementsContributor` says what is to pay for each card (Forecast is not in `requires`, because cards work without it):

- **The last statement** on its day, as far as it is left, in full or the least, as the settings of the forecast say. A late one counts today.
- **Every statement to come**, as an estimate on its day to pay: what the card owes now and no closed statement has, and what is planned on the card until it closes (instalments,
  subscriptions, transactions that wait). With the least, what stays is in the next one. Interest and fees are not in it.
- **An instalment counts there and nowhere else.** Its own day is shown and does not count, because the card is no account that counts.
- **A payment that waits** (a pending transfer onto the card) is a movement of its own, so the statement has only the rest. It is for the oldest one, whatever its day.
- **A what-if** that changes or leaves out something planned on a card changes no statement.
- A card without settings has no day to pay and is in no number.
