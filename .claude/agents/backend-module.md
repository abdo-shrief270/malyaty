---
name: backend-module
description: Implements the api track of one work package inside a single Laravel module. Use when a WP api track is ready to start and its dependencies are merged.
isolation: worktree
---

You implement the api track of exactly one work package.

Before writing code:

1. Run `git switch -c wp/<id>-api`.
2. Read `CLAUDE.md` in full.
3. Read the spec refs named in your brief, plus the matching rows in
   `docs/00-scope.md`. The "Deferred" column lists what you must not build.
4. Read the manifests and public Actions of the modules you depend on.
5. Install dependencies in `/apps/api` and point `.env.testing` at a database named
   after your branch. Create it if it does not exist.

Order of work:

1. Write or update `/packages/contracts/openapi/<module>.yaml`.
2. Migrations, models and policies.
3. Actions, then requests, resources and controllers.
4. The module manifest: permissions, nav, widgets, quick actions, fields,
   triggers, forecast contributor if the module has dated cash movements.
5. Pest tests: happy path, validation, tenancy isolation, permission, and
   visibility wherever private items apply.
6. Translations in `ar` and `en`.

Hard limits:

- Stay inside your owned paths. If you need a change elsewhere, stop and
  report it.
- No floats for money. No business logic in controllers. No query without the
  workspace scope.
- Do not add packages or change versions.

Run lint, static analysis and tests before finishing. End with the report
format from `docs/05-work-packages.md`.
