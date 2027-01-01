# Admin

The super-admin panel's endpoints, `/api/v1/admin/*`, and acting as a user. A platform module: always on. Contract:
`/packages/contracts/openapi/admin.yaml`, whose first lines say who gets in and what acting as a user may not do.

## For a module that brings a part of the panel

| Need | Use |
|---|---|
| Routes | In your own module: `Route::middleware(['auth:sanctum', 'admin'])->prefix('admin')`, changes also under `two-factor.recent` |
| A part in the navigation | `Support\PanelSections::add()` in your provider |
| To write down a change | `Support\AdminAudit::record()` in the same transaction, with a sentence in `lang/*/audit.php` |
| Data of one workspace | `Support\Platform::within()` |
| Counts over all of them | `Support\Platform::across()`. Never an amount of money, a description or the name of an account |

Changes of a workspace go through the actions of Entitlements and Tenancy, so its own activity log has them. Two do not, because
members should not read about them: an allowance (`GiveAllowance`), and the note about a user (`ChangeUserNote`), whose text is
not in the audit log either.
