# Malyaty (ماليّاتي)

Money tracking for individuals, freelancers and small companies in Egypt and the wider MENA region, on the web and on
mobile, in Arabic and English. It covers cash flow and commitments (accounts, transactions, installments, credit
cards, freelance clients, budgets, net worth, business workspaces). It is not an accounting system.

The specification is in [`docs/`](docs/00-scope.md); [`CLAUDE.md`](CLAUDE.md) holds the rules every change follows.

| Path | What it is |
|---|---|
| [`api/`](api/README.md) | Laravel 13 API (PHP 8.5, PostgreSQL 17, Redis, Horizon), including the super-admin endpoints |
| [`web/`](web/README.md) | Nuxt 4 app: marketing pages at `/`, the product under `/app`, the super-admin panel under `/admin` |
| [`mobile/`](mobile/README.md) | Flutter app for Android and iOS, and its store listing in `mobile/store/` |
| [`contracts/`](contracts/README.md) | OpenAPI file per module: the source of truth for web and mobile |
| [`docs/`](docs/00-scope.md) | Scope, architecture, data model, API, modules, work packages, [store releases](docs/store-release.md) |
| [`infra/`](infra/prod/README.md) | Production and staging stack (Docker Compose, Caddy), and the dev database setup |
| [`tools/store/`](tools/store/README.md) | Pushes the store listing to Google Play and App Store Connect |
| `.claude/` | Subagent definitions for building the work packages in git worktrees |

## Local development

Needs Docker with Compose v2.

```bash
make up
```

Builds and starts PostgreSQL 17, Redis, the Laravel API (http://localhost:8000, super-admin at `/admin`), Horizon, the
scheduler and Mailpit (http://localhost:8025), then migrates. `make test` runs the API tests against the stack's test
database, `make lint` the style and static analysis checks, `make down` stops the stack and `make reset` also drops
the database. The stack is the Compose project `malyaty-dev`; production's is `malyaty`. Run it on your own machine,
never on a server that runs production. The web and mobile apps run beside it:

```bash
cd web && pnpm install && pnpm dev        # http://localhost:3000
cd mobile && flutter pub get && flutter run
```

Each part also runs without Docker; see its README.

## Branches and releases

- Work happens on branches (`wp/<id>-<track>` for work packages) and reaches `develop` through pull requests.
- `develop` is merged into `main`. A push to `main` deploys **staging** (once the repository variable
  `STAGING_DEPLOY` is `true`).
- A `v*` tag on `main` deploys **production** after approval, and sends the mobile app to Google Play closed testing
  and TestFlight (once `STORE_RELEASE` is `true`).

## Workflows

| Workflow | Runs on | What it does |
|---|---|---|
| `api.yml` | changes under `api/` | Pint, Larastan (level 8), Pest on PostgreSQL 17 and Redis, `composer audit` |
| `web.yml` | changes under `web/` | `pnpm audit`, ESLint, type check, Vitest, the static build, a Playwright smoke test of that build |
| `mobile.yml` | changes under `mobile/` | format, `flutter analyze`, `flutter test` |
| `mobile-build.yml` | pull requests that touch the native projects | compiles Android (both flavors) and iOS, unsigned |
| `images.yml` | changes to Docker files or `infra/` | builds and smoke-runs the API and edge images, and runs `make up` |
| `store-tools.yml` | changes to `tools/store` or `mobile/store` | lint, tests and a dry run of the store listing |
| `deploy.yml`, `deploy-env.yml` | push to `main`, `v*` tag | images to GHCR, then staging or production ([`infra/prod`](infra/prod/README.md)) |
| `store-release.yml` | `v*` tag, or by hand | Android to Google Play, iOS to TestFlight ([guide](docs/store-release.md)) |
| `mobile-release.yml`, `mobile-ios-release.yml` | by hand | one signed store build |
| `store-listing.yml` | by hand | store texts, screenshots, category and age rating from `mobile/store/` |

The checks run on every branch push and pull request, limited to the paths they cover. Dependabot opens grouped
update pull requests against `develop` every week.
