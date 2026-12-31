# Contracts

The API contract, written before the implementation and merged with it (CLAUDE.md, rule 8). Web and mobile build
against these files, not against a running API.

- `openapi/<module>.yaml`: one OpenAPI file per module, owned by that module's work package.
- The capabilities schema (`GET /me/capabilities`) is `schemas/capabilities.schema.json`, used by `openapi/entitlements.yaml`.

- `openapi/kernel.yaml`: the shared pieces every module file points at with `#/components/...` (the error format,
  Money, the workspace header, pagination). The references resolve once the files are merged.

From `api/`:

| Command | What it does |
|---|---|
| `php artisan contracts:check` | Validates the files and compares them with the API routes, both ways. The test suite runs the same check, so a route without a contract entry fails CI |
| `php artisan contracts:merge` | Writes the one merged document (`storage/app/packages/contracts/openapi.json`, or `--output=`) |

In a test, `$response->assertContract()` checks that the response fits the schema the contract gives for that route
and status.
