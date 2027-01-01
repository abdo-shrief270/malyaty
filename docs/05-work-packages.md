# 05 — Work packages

The build plan for Claude Code subagents working in git worktrees. One work
package (WP) covers one module or a tight group of modules. Each WP has up to
three tracks, and each track is one branch in one worktree.

## 1. How a WP runs

```
api track  ──> contract + implementation merged to develop
                 ├──> web track     (parallel)
                 └──> mobile track  (parallel)
```

| Track | Branch | Owns |
|---|---|---|
| api | `wp/<id>-api` | `/apps/api/app/Modules/<Folder>/`, `/packages/contracts/openapi/<module>.yaml` |
| web | `wp/<id>-web` | `/apps/web/layers/<module>/` |
| mobile | `wp/<id>-mobile` | `/apps/mobile/lib/features/<module>/` + one line in `feature_registry.dart` |

Rules:

- A track starts only when every dependency is merged into `develop`.
- The api track merges first. Web and mobile tracks build against the merged
  contract and can run at the same time.
- Tracks never edit files outside their owned paths. The only shared file is
  the append-only mobile feature registry; on conflict keep both lines.
- A needed change in `Kernel` or another module is reported, not made. It
  becomes a small kernel WP that merges before the blocked track resumes.
- Merge to `develop` is done by the human after both review agents pass.
  Rebase on `develop` before merge.

### Concurrency

Run three to four tracks at once at most. The limit is review and merge
attention, not agent capacity: every merged track needs a human look at the
report, the contract diff and the migration.

### Review pipeline

```
builder agent ──> spec-reviewer ──> tenancy-auditor (api tracks) ──> human merge
```

### Gates

Stop and review by hand at these points before launching anything further:

| Gate | After | Check |
|---|---|---|
| G0 | Wave 0 | Kernel API is frozen: traits, Money, error format, capabilities shape |
| G1 | WP-106 | Transaction model and status workflow are frozen |
| G2..G6 | Each later wave | Run the persona smoke test: one workspace per persona, core flows by hand |

### The MVP comes before Wave 2

Decided on 2026-12-27 (`docs/00-scope.md`): Waves 0 and 1 open first, on the web.
That pulls WP-606 (api, web), WP-608 and WP-701 to 705 forward, cut to what
exists. Each of them comes back at full size after the waves it was written for:
a new module has to be added to the export and to the purge
(`apps/api/app/Modules/AccountData/README.md`), and to the security review.

## 2. Launch brief template

Give this to the builder agent, filled in from the tables below:

```
You are implementing WP-<id> (<name>), track: <api|web|mobile>.

Read first: CLAUDE.md, then <spec refs>.
Scope and v1 depth: docs/00-scope.md, row(s) "<feature>".
Owned paths: <paths>.
Dependencies already merged: <WP ids>.

Deliver the track to the Definition of done in CLAUDE.md.
If the spec is ambiguous or you need a change outside your owned paths,
stop and report instead of improvising.
Finish with the report format from docs/05-work-packages.md.
```

## 3. Report format

```
## WP-<id> <track> report
Status: done | blocked
Summary: <three lines at most>
Contract changes: <endpoints added or changed>
Migrations: <tables created or altered>
Tests: <counts and the command run>
Deviations from spec: <none | list with reason>
Open questions: <none | list>
Files outside owned paths: <none | list>
```

## 4. Work packages

Spec refs use `A` = `docs/01-architecture.md` section, `D` =
`docs/02-data-model.md` section, `M` = `docs/04-modules-and-onboarding.md`
section.

### Wave 0 — Foundation

Run 000 to 004 in order, in one session, with no parallel agents: they
define what everything else depends on. 005, 006 and 007 run in parallel
after 004.

| WP | Name | Delivers | Tracks | Depends | Refs |
|---|---|---|---|---|---|
| 000 | Scaffold | Monorepo from the existing project templates (API, Nuxt, Flutter; no separate Vue SPA), Docker, CI, lint, test runners, `.worktreeinclude` for env files | all | — | CLAUDE.md |
| 001 | Kernel | Module loader, ULID and `BelongsToWorkspace` traits, `Money`, error format, pagination, idempotency, activity log writer, OpenAPI merge and validation, shared test helpers for tenancy, permission and visibility | api | 000 | A2, A4 |
| 002 | Auth | Register, login, email verify, password reset, TOTP 2FA, devices, tokens | api | 001 | A17, D-A |
| 003 | Tenancy | Workspaces, members, invites, roles, permission keys, policies base, RLS, `visibleTo` scope | api | 002 | A2, A3, D-A |
| 004 | Entitlements | Plans, usage counters, module registry, `workspace_modules`, UI prefs, capabilities endpoint | api | 003 | M1-M3, M7, D-B |
| 005 | Web shell | Nuxt shell, auth screens, i18n and RTL, design tokens, capability-driven navigation, workspace switcher, members, roles and features pages | web | 004 | M6, docs/06-design-system.md |
| 006 | Mobile shell | Same shell in Flutter, secure token storage, biometric or PIN lock, balance hiding | mobile | 004 | M6, docs/06-design-system.md |
| 007 | Admin shell | Super-admin endpoints under `/api/v1/admin` and the panel in Nuxt under `/admin`: users, workspaces, plans and quotas (plan limits, usage per workspace), module flags, impersonation with audit | api, web | 004 (web: 005) | — |

### Wave 1 — Core ledger

101, 103 and 105 run in parallel. 102 and 104 follow 101. 106 needs all of
them. 107 and 108 follow 106.

| WP | Name | Delivers | Tracks | Depends | Refs |
|---|---|---|---|---|---|
| 101 | Currency | Currencies, daily rate feed, per-workspace override. Module `multi_currency` | api, web, mobile | 004 | A4, D-C |
| 102 | Accounts | Accounts of all types, archive, private visibility (reconciliation is in 108) | api, web, mobile | 101 | A3, D-C |
| 103 | Categories and tags | Categories, default sets per language, tags | api, web, mobile | 004 | D-C |
| 104 | Contacts and dues | Contacts, dues, contact balance (settlement is in 108) | api, web, mobile | 101 | A6, D-D |
| 105 | Attachments | Upload, storage, polymorphic attach, storage quota | api, web, mobile | 004 | D-C |
| 106 | Transactions | Header and lines, transfers, status workflow, balance updates, templates, bulk, search and filters | api, web, mobile | 102-105 | A5, D-C |
| 107 | Dashboard and basic reports | Widget framework, `/dashboard`, reports by category, trend and cash flow | api, web, mobile | 106 | M6 |
| 108 | Reconciliation and settlement | Account reconciliation with an adjustment transaction and history, due settlement in full or in part through `due_payments` | api, web, mobile | 102, 104, 106 | A6, D-C, D-D |

108 exists because reconciliation and settlement both write or link a
transaction, and the `transactions` table arrives in 106. It owns the
reconciliation files inside the `Accounts` module and the settlement files
inside the `Contacts` module, with the `reconciliations` and `due_payments`
tables and their endpoints.

### Wave 2 — Money features

All depend only on Wave 1, except 202, which also follows 201 because
certificate and deposit payouts are scheduled items. The rest can be in
progress together (within the concurrency limit).

Of 201 the API is built except for reminders, and the web for salaries, other
income, expenses, subscriptions and variable bills. The API of 202 and 205 is
built. The API and the web part of 207 are built, its mobile part is not. The
web for the rest and the mobile screens are not.

| WP | Name | Delivers | Tracks | Depends | Refs |
|---|---|---|---|---|---|
| 201 | Scheduled items | Every kind, occurrence generation, auto and confirm posting, loan schedules, gam'eya | api, web, mobile | 106 | A7, D-E |
| 202 | Holdings and net worth | Holdings, valuations, metal prices, net worth and its history | api, web, mobile | 106, 201 | A9, D-G |
| 203 | People ledger and shared expenses | Loans, repayments, shared expense splits | api, web, mobile | 106, 108 | A6, D-K |
| 204 | Projects, invoicing, time | Projects, milestones, invoices with PDF and email, time entries, profitability | api, web, mobile | 106, 108 | D-H |
| 205 | Cost centers and assets | Cost centers, odometer and fuel logs, reminders | api, web, mobile | 106 | D-I |
| 206 | Budgets and goals | Three budget modes, project and cost-center budgets, goals | api, web, mobile | 106 | A11, D-J |
| 207 | Branches and departments | Both dimensions and their foreign keys | api, web, mobile | 106 | D-L |

### Wave 3 — Cards, forecast, planning

The API and the web part of 301 to 306 are built: of 304 the custom report
(also by project, cost center, branch and department), the net worth report and
the files as PDF, XLSX and CSV, of 305 the what-if scenarios and the debt payoff
planner. Reminders and the mobile parts are not.

| WP | Name | Delivers | Tracks | Depends | Refs |
|---|---|---|---|---|---|
| 301 | Credit cards | Card settings, statements, installment plans, fees, rewards | api, web, mobile | 201 | A8, D-F |
| 302 | Forecast and safe-to-spend | Contributor interface, projection, safe-to-spend, hero and forecast widgets | api, web, mobile | 201 | A10 |
| 303 | Calendar | Month view data, ICS feeds | api, web, mobile | 201 | D-M |
| 304 | Advanced reports | Dimension reports, net worth report, custom report, PDF, XLSX and CSV export | api, web, mobile | 202, 204, 205, 207 | D-G, D-N |
| 305 | Planning | What-if scenarios, debt payoff planner | api, web, mobile | 301, 302 | A10, D-M |
| 306 | Zakat | Profile, calculation, payment | api, web, mobile | 202 | D-M |

### Wave 4 — Business and cross-workspace

| WP | Name | Delivers | Tracks | Depends | Refs |
|---|---|---|---|---|---|
| 401 | Approvals | Policies, inbox, approve and reject on the status workflow | api, web, mobile | 106 | A12, D-L |
| 402 | Vendors and payables | Vendor bills as dues, payment, payables views | api, web, mobile | 104, 106, 108 | A12 |
| 403 | Custody | Custody accounts, issue, top-up, settle | api, web, mobile | 102, 401 | A12 |
| 404 | Expense claims | Claims, submission, reimbursement | api, web, mobile | 108, 401 | A12, D-L |
| 405 | Cross-workspace | Linked transfers, consolidated view | api, web, mobile | 202, 302 | A13 |

### Wave 5 — Ingestion and integrations

| WP | Name | Delivers | Tracks | Depends | Refs |
|---|---|---|---|---|---|
| 501 | Ingestion core and rules | `IngestCandidate` pipeline, duplicate check, rules engine and UI | api, web, mobile | 106 | A14, D-N |
| 502 | Inbound webhooks | Sources, signature check, mapping UI, templates, replay | api, web | 501 | A14, D-N |
| 503 | Statement import | Upload, mapping, preview, commit | api, web | 501 | A14, D-N |
| 504 | AI gateway and AI entry | Gateway, quota, receipt, text and voice to draft | api, web, mobile | 501 | A15, D-N |
| 505 | Assistant | Conversations, read-only tools, monthly insights | api, web, mobile | 304, 504 | A15 |
| 506 | Outbound webhooks | Endpoints, signing, retries, delivery log | api, web | 106 | A16, D-N |
| 507 | Public API | Workspace tokens, abilities, rate limits, rendered docs | api, web | 004 | docs/03-api.md |

### Wave 6 — Experience

| WP | Name | Delivers | Tracks | Depends | Refs |
|---|---|---|---|---|---|
| 601 | Onboarding | Personas, situation questions, AI path, review, first-run setup, member tour | api, web, mobile | 504, all module manifests | M4 |
| 602 | Discovery | Auto-enable triggers, suggestion job, features page behaviour, faded section | api, web, mobile | 601 | M5 |
| 603 | Notifications | In-app, push, email, preferences, digests | api, web, mobile | 106 | A16, D-O |
| 604 | Product analytics | Event capture, admin dashboards for activation, retention and module usage | api, web, mobile | 004 | D-O |
| 605 | Feedback and growth | Feedback and voting, super-admin feedback inbox, referrals, lifecycle emails | api, web, mobile | 603 | D-O |
| 606 | Data export and deletion | Full export, account and workspace deletion | api, web, mobile | all data modules | A17 |
| 607 | Mobile home-screen widgets | Safe-to-spend and quick-add widgets on Android and iOS | mobile | 302 | — |
| 608 | Marketing pages | Landing pages in Arabic and English, early-adopter notice | web | 005 | — |

603 and 604 depend only on early packages and can be pulled forward to any
point after Wave 1 if reminders or usage data are wanted sooner.

### Wave 7 — Hardening

Review-style packages. They produce findings and fixes across modules, so
they run one at a time on a quiet `develop`.

| WP | Name | Delivers |
|---|---|---|
| 701 | Tenancy and visibility audit | Every model, query, report, export, job and AI tool checked against rules 1 and 2 |
| 702 | Persona end-to-end suites | One Playwright suite and one mobile integration suite per persona, plus "everything on" and "essentials" |
| 703 | Performance | Indexes, N+1 removal, forecast and capabilities caching, load test of the ledger |
| 704 | Security review | Authorisation, rate limits, uploads, secrets, webhook signatures, 2FA flows |
| 705 | Launch readiness | Store listings and submission, privacy policy and terms pages, backups, monitoring, production sizing |

## 5. Claude Code setup

Set these up in WP-000 so worktree-isolated subagents behave as this plan
assumes.

| Item | Why |
|---|---|
| `.claude/settings.json` with `"worktree": { "baseRef": "head" }` | By default new worktrees branch from the remote default branch. With `head`, they branch from the checkout the orchestrating session runs in, so launch that session from an up-to-date `develop` |
| `.worktreeinclude` listing `apps/api/.env`, `apps/api/.env.testing`, `apps/web/.env` | A worktree is a fresh checkout; gitignored env files are copied only if listed here |
| `.claude/worktrees/` in `.gitignore` | Keeps worktree contents out of the main checkout's status |
| Branch rename as the builder's first step | Claude Code creates the worktree on a `worktree-<name>` branch. Builders run `git switch -c wp/<id>-<track>` before the first commit |
| One test database per worktree | Tests need PostgreSQL (RLS, enums). Each api worktree sets `DB_DATABASE` in `.env.testing` to a name derived from its branch and creates it before the first test run, so parallel tracks never share a schema |
| Dependencies per worktree | `vendor/`, `node_modules/` and Flutter packages are not shared. Each track installs only what its side needs. On a small server this is the real limit on parallelism: watch disk and memory before raising concurrency |

Subagents in worktrees take their startup instructions from the orchestrating
session, not from the worktree's own files. That is why every agent
definition tells the agent to read `CLAUDE.md` explicitly.

## 6. Dependency summary

```
000 > 001 > 002 > 003 > 004 > {005, 006, 007, 101, 103, 105, 507, 604}
101 > {102, 104}
{102, 103, 104, 105} > 106 > {107, 108, 201, 205, 206, 207, 401, 501, 506, 603}
108 > {203, 204, 402, 404}   201 > 202
201 > {301, 302, 303}        202 > 306        {202, 204, 205, 207} > 304
{301, 302} > 305             {202, 302} > 405
401 > {403, 404}             {104, 106, 108} > 402
501 > {502, 503, 504}        {304, 504} > 505
all manifests + 504 > 601 > 602        603 > 605        302 > 607
everything > 606 > Wave 7
```
