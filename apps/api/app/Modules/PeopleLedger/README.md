# PeopleLedger

Money lent and borrowed, and who owes what (WP-203). An optional module (`people_ledger`) for both types of workspace.
The endpoints are in `/packages/contracts/openapi/people_ledger.yaml`.

It has no table. A loan **is** a due of kind `loan` of the Contacts module. When its money moved through an account, one
transaction moved it, which says which due in its `source_ref` (`loan:<due id>`). It is paid back like every due, at
`POST /dues/{id}/settle`.

## What others use

| Need | Use |
|---|---|
| The categories of loans and of what is paid back | The keys in `Support\Loans`. They do not count: see `isCounted` in the README of Categories |
| The money of a loan | `Support\Loans::transactionOf($due)`; for a list `Loans::loadTransactions()` first. It asks nobody whether they see it: the policy of the transaction does |
| Who owes what, over all kinds of dues | `Support\PeopleBalances` |

## Rules

- **Neither income nor spending.** Lending is an expense and borrowing an income in the balances, in a category that no
  report of income and spending counts. Paying back is the same the other way round (`PaymentCategories` of Contacts).
  Someone who picks another category for it decides that it counts.
- **Both or neither.** The due and the transaction are written in one database transaction. A loan that a rule holds back is
  refused, because nobody owes money that has not moved. The transaction keeps account, amount and contact, and is
  cancelled only with the loan (`Listeners\KeepLoanTogether`, also while the module is off).
- **The due is everybody's, the transaction may not be.** Who does not see the account is told that there is a transaction
  and nothing about it, and cannot cancel the loan. The log does not say who lent from a private account, or who changes the due
  of that loan (`PrivateMoney` of Contacts).
- **The money of a loan pays no other due** (`409 transaction_in_use`), and a loan whose transaction is void is not opened
  again (`409 loan_is_taken_back`).
- **A loan is taken back by cancelling it.** While its transaction stands, the due is not deleted at `/dues`
  (`409 due_in_use`, `KeepLoanTogether::holdsDues`): the money would be gone with nobody owing it. One without a transaction,
  or whose transaction is void, can be deleted.
- **The amount of the due is the debt, not the money that moved.** It may be changed at `/dues`, for what was agreed later;
  the transaction and the balance keep what was recorded. Clients say so where it is changed and show both when they differ.

## Order of locks

As in Contacts: the account, the transaction, the contact, the balance, then the due. `CreateLoan` writes its due before
the balance moves, which is safe because nobody else can know that due yet.
