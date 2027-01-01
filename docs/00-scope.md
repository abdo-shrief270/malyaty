# 00 — Scope

What is being built, what was decided, and how deep each feature goes in v1.
"v1" means everything below. It opens in two steps, decided on 2026-12-27:

1. **The MVP, on the web.** What Waves 0 and 1 built: accounts, transactions,
   categories, contacts and dues, the dashboard, reports, reconciliation,
   private accounts and shared workspaces, with what a public launch needs
   (WP-606, WP-608 and WP-701 to 705, each cut to that size). The phone apps
   follow after a try on real phones.
2. **The rest of v1**, added to a product that is in use. Wave 2 onward waits
   until the MVP is open.

This replaces "one launch with the full scope" wherever a document still says
it.

## 1. Who it is for

| Segment | Workspace type | What they need most |
|---|---|---|
| Salaried individual | personal | Where the money goes, commitments, safe-to-spend |
| Freelancer | personal | Clients, receivables, multi-currency income, irregular cash flow |
| Household | personal, several members | Shared budget, private accounts, shared goals |
| Small company | business | Vendors, approvals, custody, claims, departments and branches |

## 2. Locked decisions

| Topic | Decision |
|---|---|
| Positioning | Cash flow and commitments. Not accounting: no double-entry, tax, e-invoicing, payroll or inventory |
| Tenancy | Tenant = workspace. Users belong to many workspaces with a role in each. Single database, `workspace_id` everywhere, Postgres RLS as a second line |
| Business workspaces | In scope at launch |
| Web | Nuxt 4 from day one. The API is the only backend for web and mobile |
| Admin | Super-admin panel in the Nuxt web app (Vue), on admin endpoints of the API. No Filament |
| Mobile | Flutter, Android and iOS together, online-only thin client |
| Languages | Arabic (RTL) and English at launch |
| Currency | Multi-currency from day one, base currency per workspace |
| Pricing | Fully free at launch. Paid plans later, once real usage is visible. Plans, entitlements and quotas exist from day one with a single free plan |
| Launch | First an MVP on the web with Waves 0 and 1, then the phone apps, then the rest of v1 |
| SMS parsing | Deferred. The ingestion pipeline must accept it later as one more source type |
| Adaptive UI | Onboarding decides enabled modules. Navigation, dashboard widgets, quick actions and form fields differ per workspace, role and user |
| Build method | Claude Code subagents in git worktrees, one work package per worktree |

## 3. Explicitly out of scope

- Stock, fund or crypto portfolios with live prices
- Payroll, inventory, purchase orders
- Tax calculation and official e-invoicing
- Bank feeds and SMS parsing
- Offline-first mobile sync
- WhatsApp and SMS notifications
- Payment gateway and billing screens (entitlements exist, charging does not)
- Multi-step approval chains

## 4. Features and v1 depth

Every feature is in v1, not in the MVP. The "Deferred" column is what a feature does
not do in v1, so agents do not over-build.

### Ledger

| Feature | v1 includes | Deferred |
|---|---|---|
| Accounts | Cash, bank, wallet, credit card, custody. Opening balance, per-account currency, archive, private visibility, include/exclude from safe-to-spend | Bank feeds |
| Transactions | Income, expense, transfer. Lines (split across categories and dimensions), tags, attachments, status workflow, search, filters, bulk edit | — |
| Templates and favorites | Saved payloads, one-tap post, per-user or shared | — |
| Reconciliation | Enter the real balance, record an adjustment transaction, keep history | Statement line matching |
| Multi-currency | Rate captured per transaction, daily rate feed, per-workspace manual override | FX gain and loss reports |
| Attachments | Receipts, contracts, warranties on transactions, holdings, dues, cost centers. Warranty expiry reminder | OCR search inside documents |

### Commitments and cards

| Feature | v1 includes | Deferred |
|---|---|---|
| Scheduled items | Installments, subscriptions and renewals, variable bills with estimate then actual, loans with schedule (flat and reducing balance), gam'eya (own payments plus own payout turn), salary and other recurring income. Per-item posting mode (auto or confirm), reminders | Gam'eya organizer mode (collecting from members), loan refinancing |
| Credit cards | Limit, statement day, due day, minimum due, statements, installment plans on the card, fee and interest transactions with suggested amounts, reward log with estimated cashback | Bank-specific interest engines, points catalogs |

### Net worth and people

| Feature | v1 includes | Deferred |
|---|---|---|
| Holdings | Certificates, deposits, gold, vehicles, property, equipment. Valuation history, automatic gold valuation (grams x karat price), certificate payouts as scheduled inflows, monthly net worth snapshots | Stocks, funds, crypto |
| People ledger | Loans given and taken, partial repayments, per-contact balance | Inviting a contact to view their balance |
| Shared expenses | One payer, equal, exact or percentage split, dues created per person | Multi-payer groups, settlement optimisation |
| Zakat | Estimator: nisab basis (gold or silver), hawl date, which assets count, breakdown, record payment. Always labelled as an estimate | School-specific rule sets, trade inventory, livestock, crops |

### Freelance

| Feature | v1 includes | Deferred |
|---|---|---|
| Clients and projects | Clients as contacts, fixed or hourly projects, milestones that create receivables, project expenses, profitability per project and client | Tasks, Gantt |
| Invoicing | Numbered invoices from milestones, time entries or manual items. PDF in Arabic or English with logo, send by email, mark sent or paid, payment settles the receivable | Tax lines, online payment links, e-invoicing |
| Time tracking | Manual entries (date, minutes, note, billable), effective hourly rate, add to invoice | Live timer, timesheet approval |

### Planning

| Feature | v1 includes | Deferred |
|---|---|---|
| Budgets | One budget mode per workspace: category limits, envelopes, or percentage groups. Project and cost-center budgets work in any mode. Threshold alerts, rollover | Several modes at once, yearly budgets |
| Savings goals | Target amount and date, contributions, progress, suggested monthly amount | Automatic transfers |
| Cost centers and assets | Cost center per asset, cost reports, odometer and fuel logs with consumption and cost per km, reminders by date or distance. Works for any asset, not only vehicles | Device integrations |
| Dashboard | Widget grid driven by capabilities. Hero widget: safe-to-spend. Forecast chart below. Users reorder and hide widgets | Custom widget builder |
| Forecast | Daily projected balance for 12 months from scheduled items, dues, card statements and optional average variable spend | Statistical prediction |
| What-if | Saved scenarios (add or remove a scheduled item, one-off purchase, income change) overlaid on the forecast | — |
| Debt payoff planner | Snowball and avalanche across loans, cards and installments, extra-payment simulation | — |
| Calendar | Month view of everything upcoming. Read-only ICS feed to subscribe from Google or Apple Calendar | Two-way calendar sync |
| Reports | By category, trend, cash flow, net worth, project profitability, cost center, department and branch. Custom report with filters, group-by and period. Export PDF, XLSX, CSV | Pivot builder |

### Business

| Feature | v1 includes | Deferred |
|---|---|---|
| Branches and departments | Dimensions on transactions, reports per branch and department, accounts per branch | Inter-branch settlement |
| Vendors and payables | Vendor contacts, bills as payable dues with due date and attachment, payment settles the due | Bill line items, purchase orders |
| Approvals | Policy per type and amount threshold, single approver step, approve or reject with comment | Multi-step chains, delegation |
| Custody | Custody account per employee, issue, spend from it, settle with receipts, return remainder | Custody limits per category |
| Expense claims | Employee submits out-of-pocket expenses, approval, reimbursement settles the payable | Per-diem rules, mileage rates |
| Cross-workspace transfer | Linked pair of transactions for a user with rights in both workspaces (owner draw, capital injection) | — |
| Consolidated view | User-level totals across workspaces in a display currency: net worth, safe-to-spend, upcoming items | Cross-workspace reports |

### Input and integrations

| Feature | v1 includes | Deferred |
|---|---|---|
| Quick entry | Manual quick add, templates and favorites | — |
| AI entry | Receipt photo, free text and voice, each producing a draft the user confirms | Auto-posting |
| Statement import | CSV and XLSX, column mapping, preview, duplicate detection | PDF statements |
| Rules | Conditions on description, amount, account, source. Actions: set category, contact, dimensions, tags | Machine-learned categorisation |
| Inbound webhooks | Sources with URL and secret, signature check, mapping UI, source templates, replay, auto-post or review per source | SMS source |
| Outbound webhooks | Signed events, retries with backoff, delivery log | — |
| Public API | Same REST API with workspace-bound tokens and abilities, docs rendered from OpenAPI | OAuth apps, no-code connectors |
| AI assistant | A chat that answers from the user's own data and prepares changes (transactions, accounts, dues, contacts, categories, features, settings). Permission-aware. Nothing is saved, changed or removed until the user approves it. Plus a monthly insight summary | Doing anything without that approval |

### Experience and platform

| Feature | v1 includes | Deferred |
|---|---|---|
| Onboarding | One question at a time, with buttons or own text: what it is for, where the money is, the main currency, the amounts, one approval. Under a minute. Later: situation questions that switch on more modules | — |
| Adaptive UI | Capability-driven navigation, widgets, quick actions and form fields. Features page, usage-based suggestions, auto-enable, faded "More" section, per-user hide | — |
| Sharing | Members, invites, four system roles, custom roles, private accounts and transactions, activity log | Field-level permissions |
| Notifications | In-app, push, email, weekly or monthly digest, per-event preferences | WhatsApp, SMS |
| Mobile | Android and iOS, parity with web core flows, biometric or PIN lock, balance hiding, home-screen widgets (safe-to-spend, quick add) | Offline-first |
| Account and security | TOTP 2FA, sessions and devices, full data export, account and workspace deletion | Passkeys |
| Growth and learning | Product analytics, in-app feedback with voting, referrals, lifecycle emails, marketing pages in Arabic and English | — |
| Monetisation readiness | Plans, entitlements, usage quotas, a visible notice at signup that paid plans are coming with an early-adopter benefit | Payment gateway, billing UI |
| Super-admin | Users, workspaces, plans, module flags, quotas, usage dashboards, feedback inbox, impersonation with audit | — |

## 5. Open decisions

These do not block Wave 0 but must be settled before the wave that needs them.

| Decision | Needed by |
|---|---|
| LLM and speech-to-text provider | WP-504 |
| Gold price source (exchange rates: Frankfurter, WP-101) | WP-202 |
| Email provider, push setup (FCM and APNs): settled, `infra/deploy/README.md` | WP-204 (email only, for invoices), WP-603 |
| File storage (S3-compatible bucket) and PDF engine | WP-105, WP-204 |
| Production hosting sizing, backups, monitoring | WP-705 |
| Privacy policy and terms for financial data | WP-705 |
