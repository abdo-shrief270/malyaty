# API

Laravel 13 on PHP 8.5 with PostgreSQL 17, Redis and Horizon. It serves the JSON API under `/api/v1`, which
includes the super-admin endpoints under `/api/v1/admin` (the panel itself is part of the web app). Authentication is Sanctum: a cookie session for the web app, tokens for mobile and the
public API.

This is the scaffold (WP-000). The Kernel module (WP-001) adds the module loader, and every feature then lives in
its own folder under `app/Modules/<Module>/` (CLAUDE.md, "Module anatomy").

## Run it

With Docker, from the repository root: `make up` (API on http://localhost:8000). Without Docker, with PHP 8.5,
Composer, PostgreSQL and Redis on the machine:

```bash
cp .env.example .env && cp .env.testing.example .env.testing
composer install
php artisan key:generate
createdb malyaty && createdb malyaty_test     # role `malyaty`, password `malyaty`
php artisan migrate
php artisan serve
```

## Commands

| Command | What it does |
|---|---|
| `composer test` | Pest: `tests/Unit`, `tests/Feature` and every `app/Modules/*/Tests` |
| `composer lint` | Pint, check only (`composer format` fixes) |
| `composer analyse` | Larastan, level 8 |

## Tests and their database

Tests run on PostgreSQL, never on SQLite: row-level security and enums need it. The database name comes from
`.env.testing` (`DB_DATABASE=malyaty_test`), and `tests/TestCase.php` refuses to run on a database whose name does
not contain `test`, so a missing `.env.testing` can never wipe the development database.

In a git worktree, give each track its own database so parallel tracks never share a schema: set `DB_DATABASE` in
that worktree's `.env.testing` and create it once with `make test-db name=malyaty_test_wp101_api`.

## Settings worth knowing

- `APP_NAME` is the product name. Never write the name in code: use `config('app.name')`.
- `WEB_URL` is the web app's origin: CORS (`config/cors.php`) and the Sanctum cookie sign-in are allowed from it only.
- `TRUSTED_PROXIES` lists the proxy addresses allowed to set `X-Forwarded-For` (the edge Caddy in production).
- The super-admin panel (`/admin` in the web app, `/api/v1/admin` here) opens to users granted with
  `php artisan admin:grant <email>`: their email address must be confirmed and, where `ADMIN_REQUIRE_TWO_FACTOR` is on
  (production by default), two-factor authentication switched on. `config/admin.php` has the other settings.
- Horizon's dashboard (`/horizon`) is open in the local environment only. The super-admin sign-in does not open it:
  its gate (`app/Providers/HorizonServiceProvider.php`) lets nobody in anywhere else.

## Images

`Dockerfile` has two targets: `dev` (the local stack, code mounted) and `prod` (FrankenPHP on port 8080, also used
for Horizon and the scheduler). `infra/deploy/README.md` describes the production stack.
