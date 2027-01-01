# 02 — Data model

PostgreSQL 17. This file is the schema contract. A work package may add
columns it needs inside its own tables; changing a table owned by another
module requires a report, not an edit.

## Conventions

- Every table has `id ulid primary key`, `created_at`, `updated_at` unless
  marked otherwise. `SD` = soft deletes.
- `T` marks a tenant table: it has `workspace_id` (indexed, RLS policy,
  `BelongsToWorkspace`). The column is not repeated in the listings.
- `amount` and `*_amount` = `bigint` in minor units. A table with amounts has
  `currency char(3)` unless a note says the currency comes from a parent row.
- `*_on` = `date`. `*_at` = `timestamptz`.
- `enum(...)` is stored as a string with a check constraint.
- `?` after a column = nullable. `fk` names the referenced table.
- The owning module is in brackets after the table name.

## A. Identity and tenancy

```
users [Auth] SD
  name | email unique | phone? | password | locale enum(ar,en)
  display_currency char(3) | timezone
  two_factor_secret? (encrypted) | two_factor_recovery_codes? (encrypted)
  two_factor_confirmed_at? | email_verified_at?
  last_workspace_id? | referred_by_code?
  super_admin_at? [Admin]   -- set only by `php artisan admin:grant`
  terms_version? | terms_accepted_at?
  purge_after?   -- the user deleted their account; a suspended user has none
  purged_at?     -- emptied: the row stays for the records that point at it

data_exports [AccountData]   -- one copy per user, over all their workspaces
  user_id fk unique | status enum(queued,ready,failed) | disk? | path? | size?
  ready_at? | expires_at?

user_devices [Auth]
  user_id fk | platform enum(web,android,ios) | name | push_token?
  token_id? (sanctum token) | last_seen_at | revoked_at?

workspaces [Tenancy] SD
  type enum(personal,business) | name | owner_id fk users
  persona enum(essentials,freelancer,business)   -- who it is for; `business` exactly when the type is (check). More with WP-601
  base_currency char(3) | country char(2) | timezone | locale
  budget_mode enum(none,category_limit,envelope,percentage)
  settings jsonb   -- card due basis, percentages... (invoices have their own table, H)
  purge_after?     -- the owner closed it; one that support closed has none

workspace_members [Tenancy] T
  user_id? fk | role_id fk | status enum(invited,active,suspended)
  invited_email? | invite_token? | invited_by? fk users | joined_at?
  unique(workspace_id, user_id)

roles [Tenancy]
  workspace_id? (null = system role) | key | name | is_system bool

role_permissions [Tenancy]
  role_id fk | permission string | unique(role_id, permission)

activity_log [Tenancy] T   (no updated_at)
  user_id? | action | subject_type | subject_id | changes jsonb
  private_to?       -- the entry is about this user's private row
  impersonated_by? fk users | impersonation_id?
                    -- a super-admin did it while acting as user_id
  ip? | user_agent?

admin_audit_log [Admin]   (global, no updated_at)
  admin_id? fk users (null = console) | action
  subject_type? (user, workspace, plan, module, feedback, announcement) | subject_id? | subject_label?
  changes jsonb | ip? | user_agent?
                    -- what was typed about a user or a workspace goes with them

admin_impersonations [Admin]   (global, no created_at or updated_at)
  admin_id fk users | user_id fk users | reason text | ip? | user_agent?
  device_id? fk user_devices         -- the session among the user's devices
  admin_device_id? fk user_devices   -- and among the admin's, before it
  started_at | expires_at | ended_at?
  ended_reason? enum(stopped,expired,session_ended)

admin_user_notes [Admin]   (global, no created_at)
  user_id unique fk users | note text | updated_by? fk users
                    -- for support only: in no answer a user can get
```

## B. Entitlements and adaptive UI

```
plans [Entitlements]
  key unique | name | is_default bool | modules jsonb | limits jsonb

workspace_subscriptions [Entitlements] T
  plan_id fk | status enum(active,ended) | started_at | ends_at? | meta jsonb

usage_counters [Entitlements] T
  metric string | period char(7) 'YYYY-MM' | value bigint
  unique(workspace_id, metric, period)

workspace_allowances [Entitlements] T
  metric | amount bigint > 0 | until? date | reason | given_by? fk users
  unique(workspace_id, metric)
                    -- on top of the plan's limit; until is the last day, in
                    -- the workspace's timezone. Only the panel shows it

module_pauses [Entitlements]   (global, no created_at or updated_at)
  module_key unique | message_ar? | message_en? (null = standard sentence)
  paused_by? fk users | paused_at
                    -- a row is a module stopped for everybody

workspace_modules [Entitlements] T
  module_key | enabled bool
  enabled_via enum(onboarding,manual,auto,suggestion)
  enabled_by? fk users | enabled_at?
  unique(workspace_id, module_key)

user_ui_prefs [Entitlements] T
  user_id fk | hidden_modules jsonb | dashboard_layout jsonb
  nav_order jsonb | quick_actions jsonb
  unique(workspace_id, user_id)

onboarding_responses [Onboarding] T
  user_id fk | path enum(persona,ai,manual,skip) | persona?
  answers jsonb | resulting_modules jsonb | completed_at?
  -- what was tapped or understood; never the typed text, names or amounts

module_suggestions [Discovery] T
  user_id fk | module_key | reason
  status enum(shown,accepted,dismissed,never) | shown_at | decided_at?
```

## C. Core ledger

```
currencies [Currency]   (code is the primary key)
  code char(3) pk | name | name_ar | symbol | symbol_ar | minor_unit smallint

exchange_rates [Currency]
  workspace_id? (null = global feed row) | rate_on | base char(3)
  quote char(3) | rate numeric(18,8) | source
  unique(workspace_id, rate_on, base, quote)

accounts [Accounts] T SD
  type enum(cash,bank,wallet,credit_card,custody) | name | currency
  opening_balance_amount | opening_on | current_balance_amount
  institution? | last_four?
  visibility enum(workspace,private) | owner_user_id? fk users
  holder_user_id? fk users   -- custody holder
  branch_id?
  include_in_safe_to_spend bool | is_archived bool | sort int
  created_by? fk users   -- only they may make it private

reconciliations [Accounts] T
  account_id fk | statement_on | currency | statement_balance_amount
  app_balance_amount | difference_amount | note?
  adjustment_transaction_id? | created_by? fk users
  -- never read without its account, whose visibility decides

categories [Categories] T
  parent_id? fk self | kind enum(income,expense) | name | icon? | color?
  budget_group enum(needs,wants,savings)? | system_key? | is_archived bool
  default_key?      -- which default category it was seeded as, kept after a rename
  sort int | created_by? fk users

category_seeds [Categories] T   -- one row once the default set was written

tags [Categories] T
  name | name_key | created_by? fk users
  unique(workspace_id, name_key)   -- the name folded: case, spaces, Arabic letter forms and marks

taggables [Categories] T
  tag_id fk | taggable_type | taggable_id

transactions [Transactions] T SD
  type enum(income,expense,transfer)
  status enum(draft,pending,posted,void)
  direction enum(in,out)   -- amounts are above zero; tells the two sides of a transfer apart
  account_id fk | amount | currency | fx_rate numeric(18,8) | base_amount
  fx_typed numeric(18,8)? | fx_typed_per char(3)?
                    -- the rate as a person typed it (one unit of `fx_typed_per`); null when it was looked up
  occurred_on | description? | contact_id? | branch_id?
  transfer_group_id? | scheduled_occurrence_id? | expense_claim_id?
  source enum(manual,template,scheduled,import,webhook,ai_receipt,ai_text,ai_voice,api)
  source_ref? | fingerprint? (indexed)
  visibility enum(workspace,private) | owner_user_id? fk users
                    -- always those of the account: private only in a private account
  created_by? fk users | approved_by? | approved_at?   -- created_by is null when a job recorded it for nobody
  voided_at? | void_reason? | meta jsonb
  search_key        -- description and line notes, folded for search
  index(workspace_id, occurred_on, id) | index(account_id, occurred_on, id)
  index(workspace_id, account_id, status)
  -- only a draft can be deleted

transaction_lines [Transactions] T
  transaction_id fk | position int | category_id? | amount | base_amount
  project_id? | department_id? | cost_center_id? | note?
  -- currency comes from the parent transaction

transaction_templates [Transactions] T
  user_id? (null = shared) | name | payload jsonb | is_favorite bool | sort int
  created_by? fk users

attachments [Attachments] T
  attachable_type | attachable_id
  kind enum(receipt,contract,warranty,invoice,statement,other)
  disk | path | original_name | mime | size bigint
  expires_on? | uploaded_by fk users
  reminded_for?     -- the `expires_on` a reminder was raised for
```

## D. Contacts and dues

```
contacts [Contacts] T SD
  name | phone? | email? | notes?
  is_client bool | is_vendor bool | is_employee bool | is_person bool
  linked_user_id? fk users | is_archived bool | created_by? fk users
  name_key | search_key   -- folded for sorting and searching: case, Arabic letter forms and marks

dues [Contacts] T SD
  contact_id fk | direction enum(receivable,payable)
  kind enum(loan,shared_expense,milestone,invoice,vendor_bill,expense_claim,other)
  title | amount | currency | settled_amount
  due_on? | status enum(open,partial,settled,cancelled)
  origin_type? | origin_id? | project_id? | notes? | created_by? fk users
  -- a vendor_bill and a loan may have no origin: neither has a table of its own.
  -- The transaction of a loan has `source_ref` loan:<due id>

due_payments [Contacts] T
  due_id fk | transaction_id fk | amount | currency | gave_category | created_by? fk users
  -- dues.settled_amount is the sum of those whose transaction is posted
```

## E. Scheduled items

```
scheduled_items [Scheduled] T SD
  direction enum(inflow,outflow)
  kind enum(subscription,variable_bill,salary,recurring_income,recurring_expense,
    loan,installment,card_installment,gameya)   -- the last four are paid in parts
  title | amount | currency (that of the account)
  account_id fk | category_id? | contact_id?
  visibility | owner_user_id?   -- those of the account
  frequency enum(weekly,monthly,quarterly,yearly,custom) | interval int
    -- custom counts days; the day of the month is that of starts_on
  starts_on | ends_on? | total_occurrences? | generated_until | next_on?
  posting_mode enum(auto,confirm) | paused_on?
  status enum(active,paused,completed) | created_by? fk users
  -- only for what is paid in parts:
  total_amount?                 -- without interest and fee: the principal of a loan
  annual_rate? numeric(7,4) | rate_method? enum(flat,reducing)          -- loan
  turn? smallint                                                        -- gameya
  fee_amount?                                                           -- card_installment
  paid_before smallint          -- payments from before the app, without occurrences

scheduled_occurrences [Scheduled] T
  scheduled_item_id fk | due_on | direction enum(inflow,outflow) | amount | currency
    -- unique (scheduled_item_id, due_on, direction): the turn of a gameya comes in
    -- on a day on which a payment goes out
  principal_amount? | interest_amount?   -- of what is paid in parts; together `amount`
  settled_with_id?              -- skipped, because that occurrence paid all that was left
  status enum(open,posted,skipped)
    -- upcoming, due and overdue follow from due_on and today; they are not stored
  transaction_id? unique | owner_user_id? | needs_person bool | problem? | tried_on? | announced_at?
```

## F. Credit cards

```
credit_cards [CreditCards] T
  account_id fk unique | currency (that of the account) | limit_amount
  statement_day smallint | due_day smallint
  min_payment_percent numeric(5,2) | monthly_interest_rate numeric(6,4)
  annual_fee_amount | annual_fee_month smallint?
  cash_advance_fee_percent numeric(5,2) | late_fee_amount
  reward_type enum(none,cashback,points) | reward_rate numeric(6,4)

card_statements [CreditCards] T
  account_id fk | currency | period_start_on | period_end_on | due_on
    -- unique (account_id, period_end_on)
  min_payment_percent numeric(5,2)   -- as agreed on when it was closed, or corrected while it is the last and not paid
  settled_balance_amount?       -- what it came to, from when it was paid on
  settled_came_in_amount?       -- what had come onto the card until then; with less, both are forgotten
  due_announced_at?
    -- balance, minimum, paid and status are read from the transactions

card_rewards [CreditCards] T
  account_id fk | currency | kind enum(cashback,points)
  value bigint | earned_on | note?
```

## G. Holdings and net worth

```
holdings [Holdings] T SD
  type enum(certificate,deposit,gold,vehicle,property,equipment,other)
  name | currency | grams numeric(14,4)? | karat smallint?
  purchase_amount? | purchased_on?
  return_rate numeric(7,4)? | payout_frequency enum(monthly,quarterly,yearly,at_end)?
  payout_amount? (typed, else worked out) | payout_account_id?
  matures_on? | scheduled_item_id?
  visibility enum(workspace,private) | owner_user_id?
  is_zakatable bool | ended_on? (archived, and its last day) | created_by?
  -- what it is worth is worked out (docs/01 §9), never stored

holding_valuations [Holdings] T
  holding_id fk | valued_on | amount
  unique(holding_id, valued_on)

metal_prices [Holdings]
  workspace_id? (null = global feed row) | price_on | metal enum(gold,silver)
  karat smallint | currency | price_per_gram numeric(20,8) | source
  -- in major units, like a rate: a gram of silver is too cheap for cents
  unique(workspace_id, price_on, metal, karat, currency)

```

## H. Freelance

```
projects [Projects] T SD
  contact_id fk (client) | name | status enum(lead,active,paused,done,cancelled)
  billing_type enum(fixed,hourly) | contract_amount? | hourly_rate_amount?
  currency | budget_amount? | starts_on? | ends_on? | notes?

project_milestones [Projects] T
  project_id fk | title | amount | due_on?
  status enum(planned,due,invoiced,paid) | due_id?
  -- due_id: what the client owes for it by itself. It stays, cancelled, while
  -- an invoice asks for the milestone, and is opened again with its void.

invoice_settings [Invoicing] T   unique(workspace_id)
  business_name? | tagline? | address? | payment_details? | default_notes?
  default_language enum(ar,en) | due_days smallint | logo_attachment_id?
  prefix | next_number int | digits smallint
  -- next_number moves under the lock of this row, when an invoice is issued.

invoices [Invoicing] T
  contact_id fk | project_id? | number? | issued_on? | due_on?
  currency | subtotal_amount | discount_amount | total_amount
  status enum(draft,sent,partial,paid,void) | language enum(ar,en)
  notes? | due_id? | issued_at? | last_sent_at? | last_sent_to? | sent_count int
  mailed_to jsonb?   -- for each address, the sent_count of the last mail to it
  sender jsonb? | client jsonb?   -- names and addresses as they were when issued
  unique(workspace_id, number)
  -- A draft is deleted for good, an issued one is only ever void. The PDF is
  -- made when it is asked for and never stored.

invoice_items [Invoicing] T
  invoice_id fk | description | quantity numeric(11,2) | unit_amount | amount
  position smallint

invoice_work [Invoicing] T   -- what an item is for: one of the two
  invoice_id fk | invoice_item_id fk | milestone_id? | time_entry_id?
  released_at?   -- set when the invoice is void
  unique(milestone_id) and unique(time_entry_id) where released_at is null

time_entries [TimeTracking] T
  project_id fk | user_id fk | worked_on | minutes int | note?
  is_billable bool
  -- What is invoiced is in invoice_work.
```

## I. Cost centers and assets

```
cost_centers [CostCenters] T SD
  type enum(vehicle,property,equipment,general) | name
  plate? | model? | is_archived bool | created_by?
  -- Distances are kilometres. `holding_id` comes with holdings.

asset_logs [CostCenters] T   -- litres, an odometer or both
  cost_center_id fk | logged_on | odometer int?
  fuel_liters numeric(8,2)? | is_full_tank bool | note? | created_by?
  transaction_id? unique   -- the expense; its amount is that of its lines with this cost center

asset_reminders [CostCenters] T   -- due_on, due_odometer or both
  cost_center_id fk | title | due_on? | due_odometer int?
  repeat_months int? | repeat_distance int?
  amount? + currency? (only shown) | scheduled_item_id?
  last_done_on? | last_done_odometer int?
  status enum(active,done) | snoozed_until? | announced_at? | created_by?
```

## J. Budgets and goals

```
budget_mode_changes [Budgets] T   -- from which month which mode holds; `workspaces.budget_mode` is the last one
  mode enum(none,category_limit,envelope,percentage) | starts_on (first of a month)
  unique(workspace_id, starts_on)

budgets [Budgets] T
  scope_type enum(category,budget_group,project,cost_center)
  scope_id? | scope_key? (needs|wants|savings for budget_group)
  period enum(monthly,total) | currency? | percent? (of the income, for budget_group)
  rollover bool | starts_on | ends_on? | alert_thresholds jsonb | created_by? fk users
  unique(workspace_id, scope_type, scope_id) where it is monthly and has no end
  -- targets of a budget_group are three rows for each month in which they changed

budget_amounts [Budgets] T   -- what a budget is from a month on; the currency is that of the budget
  budget_id fk | starts_on (first of a month) | amount
  unique(budget_id, starts_on)

envelope_allocations [Budgets] T   -- in the base currency
  month_on (first day of month) | category_id fk | allocated_amount | rollover bool
  unique(workspace_id, month_on, category_id)

budget_alerts [Budgets] T   -- an event `budget.threshold` that was raised, so that it is not raised again
  subject_type enum(budget,envelope,budget_group) | subject_key | month_on? (null for a total budget)
  threshold | for_user_id? fk users   -- set when only their own private spending got it there
  unique over all of them, nulls too

savings_goals [Goals] T SD
  name | target_amount | currency | target_on? | account_id?
  status enum(active,reached,archived) | created_by? fk users

goal_contributions [Goals] T   -- the currency is that of the goal
  goal_id fk | transaction_id? | amount | contributed_on | note? | created_by? fk users
```

## K. Shared expenses

```
shared_expenses [SharedExpenses] T
  transaction_id fk unique | title | group_label? | due_on? | created_by? fk users
  split_method enum(equal,exact,percent)
  category_id? | own_amount   -- what the own line of the transaction says

shared_expense_shares [SharedExpenses] T
  shared_expense_id fk | contact_id? (null = the payer's own share)
  position | amount | percent? (hundredths) | due_id?
```

## L. Business

```
branches [Branches] T SD
  name | code? (unique) | is_archived bool | created_by?

departments [Departments] T SD   -- two levels: a part has no parts
  parent_id? fk self | name | is_archived bool | created_by?

approval_policies [Approvals] T
  applies_to enum(expense,vendor_payment,custody_expense,expense_claim)
  min_amount | currency | approver_role_id? | approver_user_id? | is_active bool

approvals [Approvals] T
  approvable_type | approvable_id | policy_id fk
  status enum(pending,approved,rejected)
  requested_by fk users | decided_by? | decided_at? | comment?

expense_claims [Claims] T SD
  claimant_user_id fk | title | total_amount | currency
  status enum(draft,submitted,approved,rejected,reimbursed)
  submitted_at? | due_id?

cross_workspace_transfers [CrossWorkspace]   (global, not tenant-scoped)
  user_id fk | from_workspace_id fk | to_workspace_id fk
  from_transaction_id | to_transaction_id
```

Vendors and custody add no tables: a vendor is a contact with
`is_vendor`, a vendor bill is a due of kind `vendor_bill`, and a custody is an
account of type `custody`.

## M. Planning

```
forecast_settings [Forecast] T
  card_payment enum(full,minimum) | with_goals bool | unique(workspace_id)

forecast_scenarios [Planning] T
  user_id fk (whose own it is) | name | adjustments jsonb

zakat_profiles [Zakat] T
  owner_user_id fk | nisab_basis enum(gold,silver) | hawl_starts_on?
  calendar enum(hijri,gregorian)
  rules jsonb (accounts/holdings/dues that count against the default)
  unique(workspace_id, owner_user_id)  -- each member's own, seen by nobody else

zakat_calculations [Zakat] T
  owner_user_id fk | calculated_on | due_on | calendar | nisab_basis | currency
  zakatable_amount | nisab_amount | due_amount | breakdown jsonb
  unique(workspace_id, owner_user_id, due_on)

zakat_payments [Zakat] T
  calculation_id fk | transaction_id fk unique
  amount | currency | base_amount | paid_on | status (as the member saw it last)
  -- counts while the transaction is posted

calendar_feeds [Calendar] T
  user_id fk | member_id fk (goes with the membership) | name
  include jsonb | shows_amounts bool | token_hash unique
```

## N. Ingestion and integrations

```
categorization_rules [Ingestion] T
  name | priority int | conditions jsonb | actions jsonb
  applies_to jsonb (sources) | is_active bool | hits int

source_templates [WebhooksIn]   (global)
  key unique | name | mapping jsonb | signature jsonb | docs_url?

webhook_sources [WebhooksIn] T SD
  name | token unique | secret (encrypted) | signature_header?
  mapping jsonb | template_key? | default_account_id fk | default_category_id?
  posting_mode enum(auto,review) | is_active bool | last_event_at?

webhook_events [WebhooksIn] T
  source_id fk | external_id? | headers jsonb | payload jsonb
  status enum(received,processed,failed,ignored,duplicate)
  error? | transaction_id? | received_at | processed_at?
  unique(source_id, external_id)

import_batches [Imports] T
  account_id fk | attachment_id fk | format enum(csv,xlsx) | mapping jsonb
  status enum(uploaded,mapped,previewed,imported,failed)
  stats jsonb | created_by fk users

import_rows [Imports] T
  batch_id fk | row_no | raw jsonb | parsed jsonb | fingerprint
  status enum(new,duplicate,imported,skipped,error) | transaction_id?

ai_jobs [Ai]   (workspace_id? null during onboarding, so not a tenant table)
  user_id? fk | kind enum(receipt,text,voice,assistant,onboarding,insight)
  status enum(done,failed) | model | input_tokens int | output_tokens int
  cost_micros bigint? (null: not known) | error?
  -- what it cost, never what was said. Stays when the person or the workspace is
  -- removed for good, with both null

ai_settings [Ai]   (one row for the platform, none until the first change)
  is_enabled bool | monthly_limit_micros bigint? | updated_by fk users?
  warned_for char(7)? | stopped_for char(7)? (month of the last email)

ai_consents [Ai]
  user_id fk unique | version int | agreed_at

assistant_conversations [Assistant] T
  user_id fk ai_consents.user_id (cascade: no consent, no chats)
  title | last_message_at

assistant_messages [Assistant] T
  conversation_id fk | role enum(user,assistant) | content text
  figure jsonb? | suggestions jsonb? | status enum(thinking,done,failed) | error?
  idempotency_key? (hashed, unique per workspace)

assistant_photos [Assistant] T
  message_id pk fk (cascade) | mime | bytes bytea | source_hash
  -- without metadata; deleted after 30 days

assistant_actions [Assistant] T
  message_id fk | tool | input jsonb | card jsonb
  status enum(proposed,done,dismissed,failed) | error? | decided_at?

assistant_insights [Assistant] T
  user_id fk ai_consents.user_id (cascade) | month char(7) (Y-m)
  ask_id unique (new each time it is asked for) | status enum(thinking,done,failed)
  error? | headline? | points jsonb? | asked_at | written_at?
  unique(workspace_id, user_id, month) -- never shown to another member

webhook_endpoints [WebhooksOut] T SD
  url | secret (encrypted) | events jsonb | is_active bool
  failure_count int | disabled_at?

webhook_deliveries [WebhooksOut] T
  endpoint_id fk | event | payload jsonb
  status enum(pending,delivered,failed) | attempts int
  response_code? | next_retry_at?

personal_access_tokens [ApiTokens]   (Sanctum table, extended)
  + workspace_id | abilities jsonb | last_used_at | expires_at?

exports [Reports] T
  user_id fk | report ('custom', 'net_worth') | params jsonb   -- the question; rights are asked again when it is made and given away
  format enum(pdf,xlsx,csv) | locale | name
  status enum(queued,ready,failed) | disk? | path? | size? | expires_at?   -- a day; no attachment: it is only for whoever asked. disk and path are set before there is a file; failed too when an account or a holding was made private by somebody else
```

## O. Engagement

```
notifications [Notifications] T   -- ids and days only, never a name or an amount
  user_id fk | type | subject_type | subject_id | data jsonb (the day it is about)
  dedupe_key unique per user | deliver_at? (push waits until then) | read_at?
  created_at; deleted after 90 days

notification_preferences [Notifications] T
  user_id fk | event_key (a group of kinds, a digest, or `reminders.days_before`)
  channels jsonb (only what was chosen) | days_before? | last_sent_on?
  unique(workspace_id, user_id, event_key)

push_devices [Notifications]   (of a user, in no workspace)
  user_id fk | user_device_id fk unique | kind enum(web,fcm)
  address, keys? (encrypted) | address_hash unique | language | last_used_at?
  remembered_until? (a browser whose person stays signed in; without it push stops with the session)

product_events [Analytics]   (global, append-only, no updated_at)
  user_id? | workspace_id? | name | props jsonb | occurred_at | once_key? unique
  index(name, occurred_at), index(user_id, name, occurred_at)
  -- app.used and module.used { module }: once a day, for 400 days. occurred_at is
  -- the start of that day in the default timezone, never the moment

announcements [Announcements]   (global)
  text_ar? | text_en? (both once it is published) | audience enum(all,personal,freelance,company)
  opens? (a page of the app) | starts_at? | ends_at? | published_at? (null: a draft)
  created_by? fk users | updated_by? fk users
  -- draft, planned, showing or ended is worked out, never stored. ends_at is before
  -- starts_at only for one that was ended while it was planned

announcement_people [Announcements]   (global, no timestamps)
  announcement_id fk | user_id fk | seen_at | closed_at? | unique(announcement_id, user_id)

feedback_items [Feedback]   (global)
  user_id? (null: the person is gone, their public idea stayed)
  workspace_id? fk (null on delete; where they were when they wrote)
  kind enum(bug,idea,other) | title | body?
  status enum(new,planned,done,declined) | is_public bool (ideas only)
  page? (the name of the page, no ids) | platform enum(web,android,ios)
  locale | answer? | answered_at? | answer_emailed bool? (null: no answer) | admin_note?

feedback_votes [Feedback]   (global, no updated_at)
  item_id fk | user_id fk | unique(item_id, user_id)

mail_days [Operations]   (global, no id or timestamps)
  day date pk (UTC) | sent int (one for each address) | last_at

timed_tasks [Operations]   (global, no id or timestamps; the schedule, as the console last saw it)
  key pk (the command or the job) | expression | timezone
  last_run_at? | last_result? enum(ok,failed)

referral_codes [Feedback]
  user_id fk unique | code unique

referrals [Feedback]
  code_id fk | referred_user_id fk unique | status enum(signed_up,activated)
```

## Derived values (never stored unless listed above)

| Value | Computed from |
|---|---|
| Contact balance | Open `dues` by direction |
| Project profitability | Income lines minus expense lines with the `project_id`, optionally minus time cost |
| Card available limit | Limit, balance owed, remaining installment principal |
| Card statement (balance, minimum, paid, status) | The posted transactions of the card up to the statement day, and what came in after it |
| What is left of a loan | The principal of its open occurrences |
| Safe-to-spend | See architecture section 10 |
| Budget remaining | Budget amount, plus what is carried over, minus the posted expense lines in the period the member may see |
| Envelope balance | Allocations plus rollover minus spending |
| Fuel consumption, cost per km | Litres and money between two full tanks over the distance between them, for all such stretches that end in the period. The money only over stretches of which the reader sees all of it |
| Goal progress | Sum of `goal_contributions`, without those whose transaction is no longer posted |
| State of an asset reminder | From today and the last odometer of its cost center: coming, due, late, or snoozed until its day |
