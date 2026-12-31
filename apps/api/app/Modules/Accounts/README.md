# Accounts

Accounts, their balances, who sees them (WP-102), and the comparison with a statement (WP-108). A core module: always on.
The endpoints, the types and the totals are described in `/packages/contracts/openapi/accounts.yaml`. Cards are WP-301, custody
flows are WP-403.

What other modules use:

| Need | Use |
|---|---|
| To read accounts | `Account::query()->visibleTo($user)`, always, also in totals, reports and forecasts. What a member may not see answers as if it did not exist |
| An `account_id` column | A ULID with a foreign key to `accounts` (no `onDelete`). To keep a row in the workspace and the currency of its account: `foreign(['account_id', 'workspace_id', 'currency'])`, there is a unique key for it |
| An account id from a client | `Support\EntryAccounts`, inside the transaction that writes your row: `one($id, 'account_id', current: $row->account_id)`, or `many(['from_account_id' => $a, 'to_account_id' => $b], $currentIds)`. Unknown, of another workspace or somebody else's private one answer the same `422` on the field, an archived one its own; an archived account the row has already may stay. It holds the account until you commit: nobody deletes, archives, hides or shares it or changes its currency before that |
| To move a balance | `Support\AccountBalances::move($accountId, Money::of(-12500, 'EGP'))`, or `moveMany([[$from, $out], [$to, $in]])` with **all** accounts of the transaction in one call, which locks them in a fixed order. Signed change in the account's currency, inside your transaction. It checks no rights and logs nothing: your Action does. `422 balance_out_of_range` belongs in your contract |
| "Is it in use?" | `Support\AccountUsage::register('<module>', fn (string $accountId): bool => ...)` in the `boot()` of your service provider. An account in use cannot be deleted or change its currency (`409 account_in_use`). Count every row, private and deleted ones too. Deleting is soft, so a foreign key does not stand in for this |
| To follow the visibility of an account | Listen to `Events\AccountVisibilityChanged`, see below |
| To create an account | `Actions\CreateAccount::handle([...])` for the acting member, then `Actions\SwitchOnModulesForAccount::handle($account)` after the outermost transaction has ended |
| Accounts in the base currency | `Support\AccountTotals::of($query)` for a query that went through `visibleTo` |
| The number of private accounts on the members screen | `Support\PrivateAccountCount::byMember()`: `[user id => count]`. Nothing else about a private account may be shown to others |
| What a balance was at the end of a day | `Support\BalanceOnDay::of($account, '2026-03-31')` for an account that went through `visibleTo` |
| To bring an account in line with its statement | `Actions\ReconcileAccount::handle($account, ['statement_balance' => $real, 'app_balance' => $seen, 'statement_on' => ...])`, not inside `TransactionBook::together()` |
| Tests | `Testing\Accounts::make($workspace, ['type' => 'bank', 'visibility' => 'private'], 5000, as: $member)` |

## Balances

- `current_balance` = opening balance + everything that was moved. A new opening balance moves it by the difference.
- The sign is the same for every type: a purchase on a credit card is a negative change and what is owed a negative
  balance. A card's opening balance is never above zero; its current balance can be, after a refund.
- No balance goes beyond `AccountRules::MAX_AMOUNT` (the largest integer JavaScript holds exactly).
- Lock order: `EntryAccounts` first, then your rows, then `AccountBalances` once. `AccountBalances` takes
  `for no key update` and not `for update`: two entries that both hold the account would otherwise wait for each other.
- `is_archived` does not change `include_in_safe_to_spend`. Whoever adds up accounts in use filters by both.

## Visibility

- A private account belongs to `owner_user_id`. Only who created a shared account (`created_by`) can make it private,
  and only its owner can share it again; `accounts.manage` does not help. A custody is always shared.
- The activity log follows: entries from its private time stay the owner's, also after it is shared, and entries from
  its shared time stay everybody's.
- A private account switches no module on, because the module and the log entry would tell the others about it.

`AccountVisibilityChanged` is raised inside the transaction that changes the account, which holds its row: entries that
were being recorded in it are committed and visible, and no new one comes in. A listener must not be queued, reaches
**every** row of the account (other members' rows too, without `visibleTo`), and undoes the change when it throws. WP-106
has to decide what becomes of the entries other members made in an account that is hidden from them.

## Reconciliation

- The balance of a day is the opening balance plus what is posted up to and with that day. What was recorded for a day
  before the opening balance counts, as it does in `current_balance`.
- The person sends the balance they saw in the app with the real one. When it is another one by now: `409 balance_changed`
  with the new one, and nothing is recorded. So nobody corrects an entry away that came in between.
- A difference becomes one transaction, the adjustment, with the `source_ref` `reconciliation:<id>`. It keeps its amount,
  type, account, day, rate and split (`409 transaction_in_use`, module `accounts`), and can be voided. The history then
  shows it as void. A rule can hold it back, and then the balance is not the real one yet. Until that adjustment is posted
  or voided the account is not compared again (`409 adjustment_pending`), or the same difference would be recorded twice.
  `GET /accounts/{id}/balance` has it as `waiting_adjustment`.
- A reconciliation has no visibility of its own: read it through its account, which went through `visibleTo`. An account
  that has one is in use and cannot be deleted.
- **Lock order:** `ReconcileAccount` takes the account `for update` before anything else. It waits for every entry that is
  being recorded in the account, and no new one comes in. After it come the rows and the balance of the adjustment, as in
  README.md of Transactions. Lock no other account before you call it.

## Who may do what

`accounts.view` reads, `accounts.create` creates, `accounts.update` (with archive and restore) and `accounts.delete` reach
the accounts the member created, with `accounts.manage` every shared one. To reconcile takes `accounts.view` for the account
and `transactions.create`, because it changes nothing but the balance. So a viewer reads, a member also creates accounts
and changes their own, an admin and the owner change every shared one.
