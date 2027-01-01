# Kernel

What every module builds on (WP-001). After gate G0 this API is frozen: a needed change is reported and becomes a
small kernel package, it is not made from another work package.

| Need | Use |
|---|---|
| A new module | A folder under `app/Modules/` with a `module.php`. The Kernel finds it and loads `routes/api.php` (under `/api/v1`), `database/migrations/`, `lang/` (as `<key>::file.line`), `resources/views/` (as `<key>::view`), `Policies/` (`Models\Thing` is guarded by `Policies\ThingPolicy`) and the `providers` it names. No shared file is edited |
| A manifest | `Modules\Manifest` lists the entries. `core` = always on, `system` = platform module that is never shown as a feature. Permissions are `<module>.<action>` with the actions in `Manifest::ACTIONS`; `owner_only_permissions` names the ones only the owner holds |
| A ULID key | `Concerns\HasUlid` on the model, `$table->ulid('id')->primary()` in the migration |
| A tenant table | `Database\TenantTable::workspaceColumn($table)` and, after `Schema::create`, `TenantTable::secure('table')` for the row-level security policy. The model uses `Concerns\BelongsToWorkspace` |
| The current workspace | `Tenancy\WorkspaceContext`: `id()`, `workspace()`, `userId()`, `can('accounts.view')`. Never read it from the request |
| Another workspace for a moment | `WorkspaceContext::runAs($workspace, fn () => ...)`. `withoutTenancy()` is for the platform only, never for a feature module |
| A queue job on tenant data | `Concerns\WorkspaceAware`. Pass ids to the job, not models |
| A policy | Extend `Policies\ModulePolicy` and name the module. It checks the permission keys of the acting member; `update` and `delete` reach own rows unless the member also holds `manage`. In a controller without a model: `WorkspaceContext::authorize('accounts.export')` |
| Private rows | `Concerns\HasVisibility` and `->visibleTo($user)` on every list, total, report and export |
| Money | `Money\Money` (integer minor units and a currency), `Money\MoneyCast` on the model, `Money\MoneyRule` in a request |
| An error | `throw ApiException::forbidden('code')` and its siblings in `Http\Errors`. Every API error leaves as `{ error: { code, message, details } }` |
| A list endpoint | `return CursorPage::respond($query, $request, ThingResource::class)`. Order the query as the list needs; the id is added as the last column so rows that share a value are never skipped |
| A POST that moves money | The `idempotent` route middleware. A key is free again after a 4xx, and kept after a success or a server error |
| A currency or country code from a client | `Support\IsoCodes::isCurrency($code)`, `::isCountry($code)` |
| The activity log | `Activity\ActivityLogger::record('thing.updated', $thing, ActivityLogger::changes($thing))` in every mutating Action. An entry about a private row (`HasVisibility`) is kept for its owner only; read the log through `ActivityLog::visibleTo($userId)`. With `withoutActor: true` an entry about a shared row says what happened and not who did it, for when that would give away something private (a due that is paid from a private account) |
| Who really acts | `Activity\ImpersonationContext`: set while a super-admin acts as a user. The activity log writer marks its entries from it (`impersonated_by`, `impersonation_id`), also in the jobs and queued listeners of such a request. Nothing to do in a module that records through `ActivityLogger` |
| A link into the web app, in an email | `Support\WebLink::to('/invites/'.$token, $locale)`: opens the page in the language of the email |
| A queued job or email that must not be run again days later | `Queue\GoesStale`: for how many minutes a super-admin can try it again after it failed |
| A PDF | `Pdf\PdfRenderer::render($template, $data, $files)`: a Typst template of your module, in Arabic or English. What people typed goes in the data, never in the template |
| What people type | `Support\TypedText`: rules for one line or for several, without the control characters that PostgreSQL refuses |
| Text in a query string | Always valid UTF-8 without NUL bytes: anything else is answered with `422 validation_failed` before a controller sees it |
| A JSON body | An object, a list, or nothing at all. A body that is sent as JSON and is neither is answered with `422 validation_failed` on `body` before a controller sees it: an endpoint whose fields are all optional would otherwise act as if nothing had been said |
| Module on or off, plan limits | `Entitlements\ModuleGate` and `Entitlements\Quota`. The loader already puts `module:<key>` on the routes of a module that can be switched off |
| The contract | One file per module in `/packages/contracts/openapi/`. `php artisan contracts:check` compares it with the routes, `contracts:merge` writes the one document, and `$response->assertContract()` in a test checks a response against it |
| Tests | `$response->assertApiError(403, 'code')`, `->assertValidationFailed(['field'])`, `->assertContract()`; `Testing\RestrictedDatabaseRole::assume()` before asserting row-level security; `Testing\TenantFixtureTable` for a throwaway tenant table. Outside the Kernel: `Tenancy\Testing\Tenants` makes workspaces, members and roles, and `Entitlements\Testing\Features::enable($workspace, '<module>')` switches a module on (a new workspace has only the core modules on, so the routes of any other module answer `403 module_disabled` until then) |
