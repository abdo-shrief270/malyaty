# 03 — API

REST over JSON, versioned under `/api/v1`. The per-module OpenAPI files in
`/packages/contracts/openapi/` are the binding contract. This file fixes the
conventions and lists the endpoint map so contracts stay consistent across
modules.

## Conventions

| Topic | Rule |
|---|---|
| Workspace | Header `X-Workspace-Id` on every tenant route. Missing or not a member: `403 workspace_forbidden` |
| Auth | Web: Sanctum cookie. Mobile and public API: `Authorization: Bearer` |
| Language | `Accept-Language: ar` or `en` for messages |
| Ids | ULID strings |
| Money | `{ "amount": 125050, "currency": "EGP" }`, minor units, never a float |
| Dates | `YYYY-MM-DD` for business dates, ISO 8601 UTC for timestamps |
| Lists | Cursor pagination: `?cursor=&limit=` (default 25, max 100). Response `{ data, meta: { next_cursor } }` |
| Filters | `?filter[field]=value`, ranges as `filter[occurred_on][from]` and `[to]` |
| Query text | UTF-8. Anything else is `422 validation_failed` on the parameter, on every route |
| JSON body | An object or a list. Anything else that is sent as JSON is `422 validation_failed` on `body`, on every route |
| Sorting | `?sort=-occurred_on` |
| Includes | `?include=lines,contact` for allowed relations only |
| Idempotency | `Idempotency-Key` header accepted on every POST that creates money movement |
| Errors | `{ "error": { "code", "message", "details" } }`. Validation is `422` with `details.fields` |
| Module off | Calling a route of a disabled module returns `403 module_disabled` |
| Module paused | A super-admin stopped it for everybody for now: `503 module_paused` with `details.module` and `details.message` for people |
| Quota | `429 quota_exceeded` with `details.metric` and `details.resets_on` |
| Rate limit | 300 requests a minute for each user, or for each address without a sign-in: `429 rate_limited` with `details.retry_after`. Sign-in, codes, emails, uploads and exports have tighter limits of their own. The public API (WP-507) takes its limits from the plan |

Standard verbs per resource: `GET /x`, `POST /x`, `GET /x/{id}`,
`PATCH /x/{id}`, `DELETE /x/{id}`. The map below lists only resources and
non-CRUD actions. "CRUD" means those five routes.

## Endpoint map

### Auth and user (no workspace header)

```
POST /auth/register | /auth/login | /auth/logout
POST /auth/token                      mobile: issue device token
POST /auth/password/forgot | /auth/password/reset
POST /auth/email/verify | /auth/email/resend
POST /auth/2fa/enable | /auth/2fa/confirm | /auth/2fa/disable | /auth/2fa/challenge
GET  /me        PATCH /me        DELETE /me   (with the password)
GET  /me/deletion                     what deleting the account would do
GET  /me/devices        DELETE /me/devices/{id}
GET  /me/workspaces
GET  /me/consolidated                 totals across workspaces
GET  /me/data-export | POST /me/data-export | POST /me/data-export/link
GET  /data-exports/{id}/download      signed link, no session
```

### Workspace, members, entitlements

```
workspaces                 CRUD (create needs no header)
GET   /me/capabilities
members                    CRUD + POST /members/invite, POST /invites/{token}/accept
roles                      CRUD + GET /permissions
GET   /modules             PATCH /modules/{key}  { enabled }
GET   /me/ui-prefs         PUT /me/ui-prefs
GET   /activity
GET   /usage
onboarding                 POST /onboarding/interpret, POST /onboarding/complete
                           (both without a workspace: complete makes it)
GET   /me/ai               PUT|DELETE /me/ai/consent
suggestions                GET /suggestions, POST /suggestions/{id}/accept|dismiss|never
```

### Core ledger

```
accounts                   CRUD + POST /accounts/{id}/archive
                           PATCH restores it: { is_archived: false }
                           POST /accounts/{id}/reconcile, GET /accounts/{id}/reconciliations
                           GET /accounts/{id}/balance?on=
categories                 CRUD + POST /categories/reorder
tags                       CRUD
contacts                   CRUD + GET /contacts/{id}/balance
dues                       CRUD + POST /dues/{id}/settle
                           DELETE /dues/{id}/payments/{payment}
transactions               CRUD + POST /transactions/transfer
                           POST /transactions/{id}/post | /submit | /void
                           POST /transactions/bulk
templates                  CRUD + POST /templates/{id}/use
attachments                POST /attachments (multipart), GET /attachments/{id}, DELETE
                           GET /attachments/{id}/download   the signed link in the answer
currencies                 GET /currencies            no workspace header, also with the module off
exchange-rates             GET /exchange-rates?on=, PUT|DELETE /exchange-rates/override
```

### Commitments and cards

```
scheduled-items            CRUD + POST /scheduled-items/{id}/pause | /resume
                           POST /scheduled-items/preview   (schedule before saving)
                           POST /scheduled-items/{id}/early-settle   (loans and instalments)
                           a `purchase_id` is voided and becomes instalments; deleting the item removes that debt
scheduled-occurrences      GET (filter by range, status)
                           POST /scheduled-occurrences/{id}/confirm | /skip | /reopen
credit-cards               GET /cards, GET/PUT /accounts/{id}/card
                           GET/POST /accounts/{id}/card/suggestions   (fees and interest)
card-statements            GET /accounts/{id}/statements
card-rewards               GET, POST /accounts/{id}/rewards, DELETE /accounts/{id}/rewards/{reward}
```

### Net worth and people

```
holdings                   CRUD + POST /holdings/{id}/valuations
metal-prices               GET /metal-prices?on=, PUT /metal-prices/override
GET /net-worth             current breakdown
GET /net-worth/history     ?months=12, worked out, no snapshots
loans                      thin wrapper: GET, POST /loans (creates a due of kind loan + transaction),
                           GET /loans/{id}, POST /loans/{id}/cancel; paid back at /dues/{id}/settle
people-balances            GET: who owes what, dues of all kinds together
shared-expenses            CRUD, of a new expense or one that is recorded
zakat                      GET /zakat (today's estimate), GET/PUT /zakat/profile, POST /zakat/calculate,
                           GET /zakat/calculations, POST /zakat/calculations/{id}/pay
```

### Freelance

```
projects                   CRUD + GET /projects/profitability | /projects/{id}/profitability
milestones                 create, change, delete under /projects/{id}/milestones
                           + POST .../{id}/due | /undo
invoices                   CRUD (drafts) + POST /invoices/{id}/issue | /send | /pay | /void,
                           GET /invoices/{id}/pdf
GET  PATCH /invoice-settings   PUT DELETE /invoice-settings/logo
time-entries               CRUD
```

### Planning

```
cost-centers               CRUD + GET /cost-centers/{id}/summary?from=&to=
asset-logs                 GET POST /cost-centers/{id}/logs   PATCH DELETE .../{log}?cancel_transaction=   (POST can record the expense)
asset-reminders            GET POST /cost-centers/{id}/reminders   PATCH DELETE .../{reminder} + POST .../done   .../snooze
budgets                    CRUD + GET /budgets/status?month=   PUT /budgets/category-limits
envelopes                  GET/PUT /envelopes?month=
PUT  /workspace/budget-mode
goals                      CRUD + GET POST /goals/{id}/contributions   DELETE /goals/{id}/contributions/{contribution}
GET  /dashboard            widget data for the caller's layout
GET  /forecast?months=&variable=   GET /safe-to-spend   GET/PUT /forecast/settings
scenarios                  CRUD + GET /scenarios/{id}/forecast   POST /scenarios/preview
GET  /debt-plan?method=snowball|avalanche&extra=
GET  /calendar?from=&to=
calendar-feeds             CRUD; public GET /ics/{token}
```

### Reports

```
GET  /reports/by-category | /trend | /cash-flow            net worth over time: GET /net-worth/history
GET  /reports/projects | /cost-centers
GET  /reports/groups                                       what the caller can group by; modules add theirs
POST /reports/custom       spending, income or both, by any of them (departments and branches with their modules)
POST /reports/export       pdf | xlsx | csv, made in the background; returns an export id
GET  /exports/{id}         GET /exports/{id}/download      the caller's own, for 24 hours
```

### Business

```
branches                   CRUD + PUT /branches/{id}/accounts   GET /branches/summary?from=&to=
departments                CRUD + GET /departments/summary?from=&to=
vendor-bills               CRUD + POST /vendor-bills/{id}/pay
approval-policies          CRUD
approvals                  GET (inbox), POST /approvals/{id}/approve | /reject
custodies                  POST /custodies (create account + issue),
                           POST /custodies/{id}/top-up | /settle
expense-claims             CRUD + POST /expense-claims/{id}/submit | /reimburse
POST /cross-workspace/transfers        (no workspace header; body names both)
```

### Ingestion and integrations

```
rules                      CRUD + POST /rules/test
webhook-sources            CRUD + POST /webhook-sources/{id}/rotate-secret
GET  /source-templates
webhook-events             GET, POST /webhook-events/{id}/replay
POST /hooks/{token}        public inbound endpoint (no auth, signature checked)
imports                    POST /imports (upload), PUT /imports/{id}/mapping,
                           GET /imports/{id}/preview, POST /imports/{id}/commit
POST /ai/receipt | /ai/text | /ai/voice      each returns a draft transaction
assistant                  GET|POST /assistant/conversations, GET|DELETE /assistant/conversations/{id},
                           POST /assistant/conversations/{id}/messages,
                           GET /assistant/messages/{id}/photo,
                           POST /assistant/actions/{id}/confirm|dismiss
GET|POST /assistant/insights?month=      POST asks for it, with the month in the body
webhook-endpoints          CRUD + GET /webhook-endpoints/{id}/deliveries,
                           POST /webhook-deliveries/{id}/retry
api-tokens                 GET, POST, DELETE
```

### Engagement

```
notifications              GET, GET /notifications/summary (how many are unread),
                           POST /notifications/{id}/read, POST /notifications/read-all
GET/PUT /notification-preferences
GET  /push-config          what a client needs to ask for push, null when not set up
push-devices               GET, POST, DELETE, POST /push-devices/{id}/test
POST /events               which screens were opened (batched, no workspace header)
feedback                   GET ?scope=mine|ideas, POST, DELETE /feedback/{id}
                           POST, DELETE /feedback/{id}/vote
                           (no workspace header)
GET  /announcements/current            the line at the top of the app, or null
                           POST /announcements/{id}/seen | /close   (no workspace header)
GET  /referral
```

### Super-admin (no workspace header)

A browser session of a super-admin only, never a token. Every change needs a
recent second factor. The rules are in the head of
`/packages/contracts/openapi/admin.yaml`.

```
GET  /admin/session                   may this session use the panel
admin/users                GET, GET /admin/users/{id}
                           PUT /admin/users/{id}/note                  { note }
                           POST /admin/users/{id}/suspend | /restore | /sign-out
                           DELETE /admin/users/{id}/devices/{device}
admin/workspaces           GET, GET /admin/workspaces/{id}
                           GET /admin/workspaces/near-limit            how many are close to a limit
                           PUT, DELETE /admin/workspaces/{id}/allowances/{metric}  more than the plan
                           PUT /admin/workspaces/{id}/plan
                           PATCH /admin/workspaces/{id}/modules/{key}  { enabled }
                           POST /admin/workspaces/{id}/close | /restore
admin/plans                CRUD + GET /admin/plan-options
GET  /admin/modules        GET /admin/audit-log
                           POST, DELETE /admin/modules/{key}/pause     stop a feature for everybody
GET  /admin/growth?days=7|30|90&account_type=all|personal|freelance
GET  /admin/users/{id}/activity       GET /admin/workspaces/{id}/activity
admin/feedback             GET, GET /admin/feedback/summary, GET, PATCH /admin/feedback/{id}
                           (the first two take filter[user_id])  POST /admin/feedback/{id}/answer
GET  /admin/ai             ?month=2026-12: cost and use of Claude (ai.yaml)
                           PATCH /admin/ai/settings, GET /admin/users/{id}/ai
admin/announcements        CRUD, PATCH { ends_now: true } ends one by the server's clock
GET  /admin/system         queue, emails, files, services and timed work
                           GET /admin/system/failed-tasks, DELETE /admin/system/failed-tasks/{id}
                           POST /admin/system/failed-tasks/{id}/retry | /admin/system/failed-tasks/retry (all)
                           Without `can_retry`: 409 task_not_retryable, and left out of all
POST /admin/impersonations            act as a user, for support
GET  /impersonation        DELETE /impersonation    (the user's session, not the panel's)
```

## Response shape notes

- Every transaction response includes `status`, `lines[]`, `visibility`, and
  `can` (a map of allowed actions for the caller) so clients never recompute
  permissions.
- Every list of money rows includes `meta.totals` in the workspace base
  currency, already filtered by visibility.
- `GET /dashboard` returns `{ widgets: [{ key, data }] }` only for widgets
  present in the caller's capabilities, in the caller's layout order.

## Public API

The public API is the same set of routes. Differences:

- Tokens are bound to one workspace, so `X-Workspace-Id` is optional and must
  match if sent.
- A token's abilities are a subset of the creating user's permissions at
  creation time and are re-checked against current permissions on each call.
- Auth, member management, role management, token management and
  cross-workspace routes are not available to tokens.
- Documentation is rendered from the merged OpenAPI files.
