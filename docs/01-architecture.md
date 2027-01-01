# 01 — Architecture

The cross-cutting rules every module follows. Table and column names refer to
`docs/02-data-model.md`.

## 1. System shape

```
Nuxt (web, /admin) ─┐
Flutter ────────────┼──> Laravel REST API ──> PostgreSQL
Public API ─────────┘         │
                              ├──> Redis (cache, queues via Horizon)
                              ├──> object storage (attachments, exports, PDFs)
                              └──> AI gateway, rates feed, mail, push
```

One Laravel application serves the API, including the super-admin endpoints
under `/api/v1/admin`. The super-admin panel is part of the Nuxt app, under
`/admin`; there is no server-rendered admin and no Filament. Web and mobile
hold no business logic beyond presentation and input validation.

## 2. Tenancy

- Tenant = `workspaces` row. `type` is `personal` or `business`.
- `workspace_members` links users to workspaces with one role each.
- Every tenant table has `workspace_id` and uses `BelongsToWorkspace`, which
  adds a global scope and fills the column on create.
- The `ResolveWorkspace` middleware reads `X-Workspace-Id`, checks active
  membership, and binds the workspace for the request. Queue jobs carry the
  workspace id and bind it before handling.
- Row-level security: each tenant table has a policy
  `workspace_id = current_setting('app.workspace_id')::text`. The middleware
  sets the setting on the connection for the request and resets it afterwards.
  RLS is the safety net; the application scope is still mandatory.
- Global tables (no tenant): `users`, `currencies`, `plans`,
  `source_templates`, system `roles`, and global rows of `exchange_rates` and
  `metal_prices`.
- Primary keys are ULIDs.

## 3. Who sees what

A feature is visible when all four layers allow it:

| Layer | Source | Answers |
|---|---|---|
| Plan | `workspace_subscriptions` + `plans.modules` | Is the module included? |
| Workspace | `workspace_modules.enabled` | Did the owner turn it on? |
| Role | `role_permissions` | May this member use it? |
| Personal | `user_ui_prefs.hidden_modules` | Did this user hide it? (cosmetic only) |

Data visibility is separate from feature visibility:

- `accounts.visibility` and `transactions.visibility` are `workspace` or
  `private`. Private items have `owner_user_id`.
- `visibleTo($user)` returns workspace-visible rows plus the user's own
  private rows. A transaction on a private account is private.
- Workspace owners do not see other members' private items. They see that a
  private account exists (name hidden, balance hidden) only in the members
  screen count.

### Permissions

Permission keys are `<module>.<action>` with actions `view`, `create`,
`update`, `delete`, `approve`, `export`, `manage`. System roles:

| Role | Rights |
|---|---|
| owner | Everything, plus workspace deletion, ownership transfer, plan |
| admin | Everything except ownership and plan |
| member | View shared data, create and edit own entries, no settings |
| viewer | Read-only on shared data |

Custom roles are per-workspace rows in `roles` with any set of permission
keys. Policies check permission keys, never role names.

## 4. Money

- `*_amount` columns are `bigint` minor units with a sibling `currency`.
- `currencies.minor_unit` gives the exponent (EGP 2, KWD 3, JPY 0).
- Each transaction stores `fx_rate` (transaction currency to workspace base)
  and `base_amount`. Reports aggregate `base_amount`.
- Rates: `exchange_rates` holds daily global rows from the feed and optional
  per-workspace override rows. Lookup order: workspace override for the date,
  global for the date, most recent earlier global row.
- The user can edit the rate on any transaction.
- Account balances are kept in the account currency. Cross-currency totals
  convert at the current rate and are labelled as converted.

## 5. Transactions

### Shape

- A transaction has a header (`transactions`) and one or more lines
  (`transaction_lines`). A simple expense has one line. A split has several.
- Dimensions live on lines: `category_id`, `project_id`, `department_id`,
  `cost_center_id`. `branch_id` lives on the header.
- A transfer is two transactions of type `transfer` sharing
  `transfer_group_id`, one outflow and one inflow. Currencies may differ.
- Dimension columns are created in the core ledger as nullable ULIDs.
  Foreign keys are added later by the module that owns the dimension.

### Status workflow

```
draft ──> pending ──> posted ──> void
  └──────────────────> posted
pending ──> void (rejected)
```

| Status | Meaning | Balance effect |
|---|---|---|
| draft | Created by AI, import, webhook review mode, or saved unfinished | None |
| pending | Waiting for approval or confirmation | None, but counted in forecast |
| posted | Final | Updates `accounts.current_balance` |
| void | Cancelled or rejected, kept for history | Reverses a posted effect |

One workflow serves approvals (business), webhook review, scheduled items in
confirm mode, AI drafts and imports. Personal workspaces post directly unless
the source says otherwise.

`accounts.current_balance` is updated inside the same database transaction as
the status change. A nightly job recomputes and reports drift.

## 6. Contacts and dues

`contacts` is one table for clients, vendors, employees and people, with role
flags. Money owed in either direction is a row in `dues`:

| kind | direction | Created by |
|---|---|---|
| loan | receivable or payable | People ledger |
| shared_expense | receivable | Shared expense: one due for each other person's share |
| milestone | receivable | Project milestone |
| invoice | receivable | Invoice |
| vendor_bill | payable | Vendors module |
| expense_claim | payable | Approved claim |

`due_payments` links a due to the transaction that settles all or part of it.
A contact's balance is the sum of open dues by direction. Dues with a
`due_on` feed the forecast and the calendar.

## 7. Scheduled items

`scheduled_items` describes anything that repeats or has a plan, in either
direction. `scheduled_occurrences` are the concrete dated instances.

- Occurrences are generated ahead for 18 months or until the item ends.
- Whether an open occurrence is upcoming, due or overdue follows from its day
  and is not stored. A daily job announces what is due, and for
  `posting_mode = auto` creates a posted transaction. For `confirm` it creates
  a pending transaction. Reminders before the day are notifications (section 16).
- Variable bills carry an estimate; confirming lets the user enter the actual
  amount.
- What is paid in parts (loans, instalments, card instalments, a gam'eya) has an
  end and all of its occurrences at once. Payments from before the app are a
  number (`paid_before`) without occurrences.
- Loans, borrowed or lent: the schedule is computed at creation (`flat` or
  `reducing`). Each occurrence stores `principal_amount` and `interest_amount`.
  The transaction gets two lines. The principal only changes hands and counts as
  neither income nor spending; the interest does.
- Gam'eya: the item has the amount of a payment, how many there are and the user's
  `turn`. It generates one outflow per month and one inflow in the turn month, so
  the direction is that of the occurrence. Both are saving and not counted.
- Card installment plans are scheduled items of kind `card_installment` whose
  account is the card. Each payment is an expense on the card on its day.
- Settling early pays all that is left with one transaction.

## 8. Credit cards

- A card is an account of type `credit_card` with a `credit_cards` row.
  Purchases are expenses on the card. Paying the card is a transfer from
  another account.
- On `statement_day` a job closes the period into `card_statements`, which keeps
  the days and the minimum percent. The balance, the minimum, what is paid and the
  status are read from the transactions each time; the balance is fixed once the
  statement is paid. Money always pays the oldest statement first.
- Available limit = limit minus balance owed minus remaining principal of
  installment plans.
- Interest, late fee and annual fee are ordinary expense transactions with system
  categories. The app suggests an amount from the card settings; the user
  confirms. The cash-advance fee is only kept to look up.
- Rewards are logged in `card_rewards`. Estimated cashback = eligible spend x
  `reward_rate`.

## 9. Net worth

- Liquid assets: account balances.
- Non-liquid assets: `holdings`, worth their latest estimate (`holding_valuations`).
- Liabilities: balance owed on cards and accounts below zero, open payable
  dues, what is left of loans and instalments without the interest to come, and
  what other modules register in `Holdings\Support\Liabilities`. Instalments of a
  card are owed once: each is on the card only from its payment on. Money that
  others owe, and a gam'eya, are not part of it.
- Gold is worth its grams times the price of that day from `metal_prices` (the
  latest one; the workspace's own price wins on its day). Nothing is revalued
  or stored.
- Certificates and deposits with payouts create a scheduled inflow item when
  the `scheduled` module is enabled. With it disabled the holding saves
  without one and the form offers to turn the module on.
- The history is worked out from balances, estimates and prices of each day, not
  from snapshots: a stored sum of everybody's would tell one member of
  another's private money, and would not follow what is entered late.

## 10. Forecast and safe-to-spend

The forecast engine asks each module for dated cash movements through a
`ForecastContributor` interface: scheduled occurrences, dues with a due date,
card statements, pending transactions, planned goal contributions. Optional:
average variable spend per day from the trailing three months. The calendar asks
the same contributors, also while `forecast` is off.

Everything is read for one member and at the rates of today. What is late counts
today, and nothing counts twice: an occurrence with a pending transaction is that
transaction, and what is planned on a card is in the statement it will be on. A
statement that is not closed yet is an estimate: what the card owes now and what
is planned on it until it closes.

Projected balance for day D = current liquid balance + all contributed
movements dated up to D.

Safe-to-spend:

```
window_end = date of the next salary or other income that repeats, or end of month if none
safe = sum(balance of visible accounts with include_in_safe_to_spend)
     - outflow occurrences due in [today, window_end], overdue ones included
     - outflows that wait to be confirmed in the window
     - payable dues due in the window
     - card amount due in the window (setting: full statement or minimum)
     - planned goal contributions in the window (setting, off by default)
```

What comes in during the window is not counted. The turn of a gam'eya, a loan that
is paid back and a due somebody may pay late are money in on their day in the
forecast, but they do not end the window: nobody lives from one to the next.
The answer names what goes out in groups: bills, card, gam'eya, loans and
instalments, dues, goals, and what waits.

What-if scenarios are lists of adjustments applied to the contributor output
before projection. The debt planner (`planning`, `GET /debt-plan`) reads loans,
card balances, installment plans and money owed to people, and simulates
snowball and avalanche orders month by month with an optional extra monthly
payment. It stores nothing. `Modules/Planning/README.md` has its rules.

## 11. Budgets

`workspaces.budget_mode` is one of:

| Mode | Behaviour |
|---|---|
| none | Reports only |
| category_limit | Monthly limit per category, alerts at thresholds |
| envelope | Income is allocated to categories each month; spending draws down the envelope; rollover per envelope |
| percentage | Categories map to needs, wants, savings; targets are percentages of income |

Project and cost-center budgets are independent of the mode. Switching mode
keeps old data and starts the new mode from the current month.

## 12. Business flows

- **Approvals.** `approval_policies` match by type and amount. A matching
  transaction is created `pending` with an `approvals` row. Approve posts it;
  reject voids it with a comment.
- **Custody.** A custody is an account of type `custody` with
  `holder_user_id`. Issuing is a transfer into it. The holder records expenses
  on it (subject to approval policy). Settling returns the remainder by
  transfer.
- **Expense claims.** A claim groups draft expense transactions. Approval
  posts them against a clearing category and creates a payable due to the
  employee. Reimbursement settles the due.
- **Vendors.** A bill is a payable due with an attachment. Payment is an
  expense transaction linked through `due_payments`.

## 13. Cross-workspace

- `cross_workspace_transfers` links one transaction in each of two
  workspaces. The Action requires the user to hold create rights in both and
  runs in one database transaction.
- The consolidated view is a user-level read that loops over the user's
  workspaces, applies each workspace's own scopes and permissions, and
  converts totals to `users.display_currency`.
- These are the only two places that cross the tenant boundary. Both live in
  the `CrossWorkspace` module.

## 14. Ingestion pipeline

Every non-manual source produces an `IngestCandidate` and goes through one
pipeline:

```
source -> normalise -> rules engine -> duplicate check -> create transaction
```

| Source | Default resulting status |
|---|---|
| Webhook, posting_mode auto | posted |
| Webhook, posting_mode review | draft |
| Statement import | posted after the user confirms the preview |
| AI receipt, text, voice | draft |
| Public API | posted (or pending under an approval policy) |

Duplicate fingerprint: account, date, amount, normalised description.
Webhooks also use `external_id`, unique per source. A future SMS source plugs
in as one more producer of `IngestCandidate`.

Inbound webhook request handling: verify signature, store the raw event,
respond `200`, process on the queue. Events can be replayed after a mapping
change.

## 15. AI gateway

One interface with provider-agnostic methods:

| Method | Input | Output |
|---|---|---|
| extractReceipt | image | IngestCandidate |
| parseText | text | IngestCandidate |
| transcribe | audio | text, then parseText |
| assist | question + conversation | answer, from tools that read, and proposals from tools that write |
| insight | a month | a line and a few points about it, from figures our reports made |
| suggestModules | free-text description | module list for onboarding |

- Every call records an `ai_jobs` row and consumes `ai_credits` from
  `usage_counters`. When the quota is exhausted the feature returns a clear
  quota error; manual entry is never blocked.
- Built so far: `Ai` (the gateway to the Claude API, consent, `ai_jobs`),
  `Onboarding` (reads typed answers) and `Assistant` (the chat). Each has a
  README.
- A photo in the chat is stripped of its metadata, kept for 30 days at most, and
  attached to the transaction that is saved from it.
- A user agrees once that what they type and the money data it needs go to
  Anthropic (`ai_consents`). Without it nothing is sent. Taking it back
  deletes their chats.
- Assistant tools call this API's own routes as the asking user, inside the
  application. So permissions, visibility, validation and activity log are
  those of the module, and there is no second set of rules.
- A tool that writes is tried in a transaction that is rolled back. What the API
  answered becomes a card; the change is made only when the user approves the
  card, and is tried again then: if it would say something else by now, the
  user is asked again.
- In a monthly insight every number is looked up among the figures that were
  sent. A point with any other number is left out.
- Model ids come from configuration, the key only from the server's
  environment (`ANTHROPIC_API_KEY`). Without a key the features are hidden.

## 16. Outbound events and notifications

Domain events are raised by Actions. Two listeners fan them out:

- Outbound webhooks to `webhook_endpoints` subscribed to the event, signed
  with HMAC, retried with backoff, recorded in `webhook_deliveries`.
- Notifications in the app, by push and by email, according to
  `notification_preferences`, plus weekly and monthly digests.

How notifications work (`apps/api/app/Modules/Notifications/README.md`):

- Each module registers its kinds and raises them from its listeners. The
  core module `notifications` knows no feature.
- A row holds ids and days. The text is made when it is read or sent, through
  `visibleTo` and the permissions of that moment.
- In the app a notification is there at once. Push and email go out between
  9:00 and 21:00 of the workspace. A push text never has an amount.
- Email is off until the member asks for it: one a day at most for what
  happened, and the digests. All of them together have a limit for a day.
- Push goes to browsers with VAPID and to the phone app through FCM, and ends
  with the session or token that registered the device.

Event names: `transaction.posted`, `transaction.voided`,
`scheduled.due`, `scheduled.posted`, `due.created`, `due.settled`,
`invoice.sent`, `invoice.paid`, `approval.requested`, `approval.decided`,
`budget.threshold`, `card.statement_closed`, `goal.reached`.

## 17. Authentication

- Web: Sanctum cookie session on the same site, CSRF protected.
- Mobile: token issued per device, stored in secure storage, revocable from
  the devices screen.
- Public API: personal access tokens bound to one workspace with abilities
  drawn from permission keys.
- 2FA: TOTP with recovery codes. Required again for sensitive actions
  (export, deletion, token creation).

## 18. Internationalisation

- UI languages: `ar`, `en`. The API localises messages from
  `Accept-Language`.
- User content is stored as entered and never translated.
- Default categories are seeded in the workspace language at onboarding.
- Numbers use Latin digits by default in both languages (user setting).
- Dates are Gregorian. Hijri appears only in zakat.

## 19. Scheduled jobs

| Job | Frequency |
|---|---|
| Generate scheduled occurrences | Daily |
| Process due occurrences | Daily, per workspace timezone |
| Reminders, and deleting notifications after 90 days | Daily at 8:00, per workspace timezone |
| Close card statements | Daily |
| Fetch exchange rates and metal prices | Daily |
| Balance integrity check | Nightly |
| Notification emails and digests | Daily at 9:00 per workspace timezone; digests on Saturday and on the 1st |
| Usage-based module suggestions | Daily |
| Purge expired exports, deleted accounts and closed workspaces | Nightly |
