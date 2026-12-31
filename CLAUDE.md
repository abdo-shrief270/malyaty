# CLAUDE.md

Context for every Claude Code session and subagent working in this repository.
Read this file first, then the docs your work package names. If a work package
brief conflicts with this file, this file wins. If this file conflicts with
`docs/`, stop and report the conflict instead of guessing.

## Product in one paragraph

A multi-tenant money management product (web + mobile) for individuals,
freelancers and small companies in Egypt and the wider MENA region. It covers
accounts, transactions, commitments and recurring income, credit cards,
freelance clients and projects, budgets, net worth, business workspaces
(vendors, approvals, custody, claims), webhooks and a public API. It is not an
accounting system: no double-entry ledger, no tax, no e-invoicing, no payroll,
no inventory.

The product name is Malyaty (ماليّاتي). Never hardcode it in code: use
`config('app.name')` in the API and the i18n key `app.name` in web and mobile.

## Stack (locked)

| Layer | Choice |
|---|---|
| API | PHP 8.5, Laravel 13, PostgreSQL 17, Redis, Horizon |
| Super-admin | Nuxt pages under `/admin` in the web app, on `/api/v1/admin` endpoints. No Filament, no server-rendered admin |
| Web | Nuxt 4, Vue 3.5, Tailwind v4, pnpm, Node 22 LTS |
| Mobile | Flutter 3.50, Riverpod, no code-generation packages |
| Auth | Sanctum: cookie session for web, tokens for mobile and public API |
| Tests | Pest (API), Vitest + Playwright (web), flutter_test (mobile) |

Do not upgrade or swap any of these inside a work package.

## Repository layout

```
/apps/api     Laravel API (the super-admin endpoints included)
/apps/web     Nuxt app: marketing pages at /, the product under /app, the super-admin panel under /admin
/apps/mobile  Flutter app (Android + iOS)
/packages     contracts: OpenAPI files per module + capabilities schema (source of truth)
/docs         Specs (see index at the bottom)
/infra        Production and staging stack (Docker Compose, Caddy), dev database setup
/tools        Store listing tools (Google Play, App Store Connect)
/.claude      Subagent definitions and worktrees
```

## Golden rules

These are not negotiable. A change that breaks one is rejected in review.

1. **Tenancy.** Every tenant table has `workspace_id`. Every tenant model uses
   the `BelongsToWorkspace` trait. The current workspace comes from the
   `X-Workspace-Id` header after a membership check, never from a request body
   or a route parameter. Never use `withoutGlobalScopes()` outside the
   `Kernel` module.
2. **Visibility.** Private accounts and transactions are filtered by the
   `visibleTo($user)` scope. Every list, report, export, forecast and AI tool
   reads through it. Totals for one member never include another member's
   private items.
3. **Money.** Amounts are integers in minor units plus an ISO currency code.
   No floats, no decimals for money. Use the `Money` value object. Every
   amount that feeds a report also stores `base_amount` in the workspace base
   currency with the `fx_rate` used.
4. **Actions.** Business logic lives in single-purpose Action classes.
   Controllers, console commands, jobs and listeners call Actions and contain no
   business rules. Every mutating Action writes to the activity log.
5. **Module boundaries.** Code for a module lives in its own folder (see
   Module anatomy). A module may depend only on modules listed in its
   manifest `requires` plus `Kernel` and the core ledger. Never edit another
   module's files from your work package.
6. **Capabilities.** Web and mobile never hardcode whether a feature exists.
   Navigation, dashboard widgets, quick actions and optional form fields all
   render from `GET /me/capabilities`.
7. **Statuses.** Only `posted` transactions change account balances. `draft`
   and `pending` never do. See `docs/01-architecture.md`.
8. **Contracts first.** The OpenAPI file for a module is written or updated
   before the implementation and merged with it. Web and mobile build against
   the contract, not against a running API.
9. **i18n.** No user-facing string is hardcoded. Every key exists in both
   `ar` and `en`. Use logical CSS properties (`ms-`, `me-`, `ps-`, `pe-`) so
   RTL works without overrides.
10. **Time.** Timestamps are UTC. Business dates (`occurred_on`, `due_on`) are
    plain dates interpreted in the workspace timezone.
11. **AI output is a draft.** Anything produced by the AI gateway creates a
    `draft` transaction or a suggestion the user confirms. It never posts.
12. **Secrets.** Webhook secrets and tokens are stored encrypted and shown
    once. Never log request bodies of auth endpoints or webhook secrets.

## Module anatomy

API (`/apps/api/app/Modules/<Module>/`):

```
module.php            manifest: key, requires, permissions, nav, widgets...
Actions/              one class per use case
Models/
Http/Controllers/     thin
Http/Requests/        validation
Http/Resources/       response shape, matches the OpenAPI file
Policies/
Jobs/ Events/ Listeners/
database/migrations/
routes/api.php
lang/ar/  lang/en/
Tests/                Pest, runs with the module
```

`Kernel` discovers every `module.php` and loads its routes, migrations,
translations and policies. Adding a module never requires editing a shared
file in the API.

Web (`/apps/web/layers/<module>/`): a Nuxt layer with its own `pages/`,
`components/`, `composables/`, `i18n/`. Layers in `/apps/web/layers` are
auto-registered.

Mobile (`/apps/mobile/lib/features/<module>/`): `data/`, `domain/`,
`presentation/`, plus one line in the append-only
`/apps/mobile/lib/app/feature_registry.dart`.

## Work package protocol

Work is split into work packages (WPs) listed in `docs/05-work-packages.md`.

- One WP track = one branch = one worktree. Branch names:
  `wp/<id>-api`, `wp/<id>-web`, `wp/<id>-mobile`.
- A WP owns the paths listed in its row. Do not change files outside them.
  The only shared files you may touch are append-only registries, and only by
  adding lines.
- If the spec is ambiguous or you need a change in another module or in
  `Kernel`, stop and report. Do not improvise a cross-module change.
- Never start a track whose dependencies are not merged into `develop`.
- Finish with the report format in `docs/05-work-packages.md`.

## Definition of done

- Contract (`/packages/contracts/openapi/<module>.yaml`) matches the implementation.
- API: Pest tests per endpoint for happy path, validation, tenancy isolation
  (a second workspace cannot read or write), permission (a `viewer` cannot
  mutate), and visibility where private items apply.
- Web and mobile: every screen works in `ar` (RTL) and `en`, renders
  correctly with the module enabled and disabled, and handles empty, loading
  and error states.
- Lint, static analysis and tests pass locally.
- No changes outside owned paths.

## Commands

Available once WP-000 has landed:

```
root:    make up | make test | make lint | make down   (Docker dev stack)
api:     composer test | composer lint | composer analyse
web:     pnpm lint | pnpm typecheck | pnpm test | pnpm test:e2e
mobile:  flutter analyze | flutter test
```

## Docs index

| File | Read it when |
|---|---|
| `docs/00-scope.md` | You need to know what is in v1 and what is deferred |
| `docs/01-architecture.md` | Always, before your first WP |
| `docs/02-data-model.md` | You touch the database |
| `docs/03-api.md` | You write or consume endpoints |
| `docs/04-modules-and-onboarding.md` | You touch navigation, widgets, modules or onboarding |
| `docs/05-work-packages.md` | You start, review or report a WP |
| `docs/06-design-system.md` | You build or change any screen on web or mobile |
| `docs/launch.md` | You prepare the public opening, or want to know what is left for it |
| `docs/store-release.md` | You release the mobile app or change its store listing |
| `infra/deploy/README.md` | You deploy, or change the production stack |
