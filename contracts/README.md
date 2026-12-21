# Contracts

The API contract, written before the implementation and merged with it (CLAUDE.md, rule 8). Web and mobile build
against these files, not against a running API.

- `openapi/<module>.yaml`: one OpenAPI file per module, owned by that module's work package.
- The capabilities schema (`GET /me/capabilities`) arrives with WP-004.

WP-001 (Kernel) adds the merge and validation step that turns the module files into one document and checks the
implementation against it. Until then this folder is empty.
