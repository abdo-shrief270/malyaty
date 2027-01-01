# AccountData

What a person can do with their own data (WP-606): take a copy of it, and delete their account. The contract is
`/packages/contracts/openapi/account_data.yaml`. The privacy policy (`apps/web/layers/site`) promises what is done here, so change both
together.

## Deleting

| When | What happens |
|---|---|
| At once | `DELETE /me`: signed out everywhere, own workspaces closed, memberships gone, an email. `DELETE /workspaces/{id}` by the owner closes one workspace. Both set `purge_after`, `product.deletion_days` (30) ahead |
| Until then | Support can restore the user and each workspace in the panel, which clears the date. The email address stays taken |
| Every night | `account:purge` (03:30 UTC) removes what is due |

A workspace or a user that **support** closed or suspended has no `purge_after` and is never removed by itself.

The panel's audit log keeps what was done, without names and without what an admin typed about them: a new key of free text in
`AdminAudit::record()` goes into `PurgeUser` or `PurgeWorkspace`.

`PurgeWorkspace` deletes the files, then the row; the foreign keys take everything else along. What Claude cost (`ai_jobs`)
stays, so that the bill of a past month stays true: without the workspace, and without the person once their account goes. `PurgeUser` empties the row
in `users` and keeps it, because the records in the workspaces of others point at it: they read "Deleted account".
Their zakat and their private holdings go first. `ErasePrivateAccounts` removes their private accounts there. A payment of a shared due or of the zakat of somebody else, what was put
aside for a goal and a transfer to a shared account keep their amount and day, so that nobody else's numbers change. The split of an expense from such an account goes with it; what the
others owe stays, as dues that members change themselves.

After a restore from a backup, run `php artisan account:purge` before the app opens: the backup may still hold people who
are gone (`infra/deploy/README.md`, "Backups").

## The copy

`POST /me/data-export` queues `BuildDataExportJob` on the `long` queue, which has its own Horizon worker. One that failed can be
tried again from the system page of the panel, also days later. The zip lies on the
attachments disk under `exports/` for seven days and is opened with a signed link of five minutes. Of a workspace the user
owns it holds everything they see there; of somebody else's only what they recorded themselves. `WorkspaceExport` reads
through `visibleTo`, the policies and the permissions of the role. Chats and insights are in it for their own member only. What
belongs to the person and to no workspace is in `BuildDataExport`: the profile, the devices, what they wrote to us.

## For a new module

- A tenant table needs `TenantTable::workspaceColumn()` and nothing more to be purged. Files or anything else outside the
  database: add it to `PurgeWorkspace`.
- A column that points at `users`: the test "has decided for every table" fails until you decide what `PurgeUser` does.
- Something the user would want to take along: add a table to `WorkspaceExport`.
