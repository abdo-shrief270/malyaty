# Attachments

Files on the records of other modules (WP-105): receipts, contracts, warranties. A core module, always on.

## For a module whose records carry files

1. Register the model when your provider boots. The alias is what the API and the database store:

   ```php
   $this->app->make(AttachableTypes::class)->register('transaction', Transaction::class, 'transactions');
   ```

   The model must be a tenant model (`BelongsToWorkspace`) with a policy that answers `view` and `update`. The alias
   enters Laravel's morph map, so it is also the model's `subject_type` in the activity log: register it in the same
   package that creates the model. The planned aliases are `transaction`, `holding`, `due` and `cost_center`.
2. Add the trait `Concerns\HasAttachments` for the `attachments` relation (oldest first).
3. In your resource: `'attachments' => AttachmentResource::ofRecord($this->resource)`, and
   `$ref: "#/components/schemas/Attachment"` in your contract. In a list, load the relation first
   (`->with('attachments')`). It is empty for a member without `attachments.view`.
4. When a record is deleted **for good**, call `Actions\DeleteRecordAttachments` first, in the same transaction. A
   database cascade would skip it and leave the files and the used storage behind. A soft delete needs nothing: the
   files are out of reach with the record and come back with it.

## What there is

| Need | Use |
|---|---|
| Attach a file from code (a PDF you made, an AI receipt) | `Actions\AddAttachment::handle($record, $file, $name, $kind, $userId, $expiresOn)`. Checks type and size, not rights |
| Try a change with a file in it, and roll it back | `Support\FileStore::withoutWriting($callback)`: everything is checked and counted, and the disk is left alone |
| Delete one file | `Actions\DeleteAttachment` |
| Delete all files of a record | `Actions\DeleteRecordAttachments` |
| The record behind an alias, if the user may see it | `Support\AttachableTypes::visible($alias, $id, $user)` |
| Tell somebody that a warranty ends | Done by `Support\AttachmentNotifications`. For more, listen to `Events\AttachmentExpiring`, see below |

## Rules

- **Access follows the record.** `attachments.view` and the record's `view`; `attachments.create` or
  `attachments.delete` and the record's `update`. Both are needed. Who uploaded the file does not matter. A record the
  user may not see, or whose module is off, counts as not there (`Policies\AttachmentPolicy`). While a super-admin has
  the module paused, the routes here answer `503 module_paused` like its own (`AttachableTypes::ensureNotPaused()`), and
  jobs go on.
- **The type is read from the content** (`Support\FileInspector`), never taken from the client.
- **Links.** `download_url` is signed and works for 5 minutes without a session or token. It goes through this
  module's own route on every disk, which sends the safe headers (`Support\DownloadLink`). It is made for the acting
  member, so build `AttachmentResource` only where one acts. When it is opened, `Support\DownloadAccess` asks again
  whether that member is active and may view the file; otherwise `404`. A link made while a super-admin acts as the
  member also ends with that session.
- **Office files** count as what `[Content_Types].xml` declares (`Support\OfficeFile`). Anything with macros is refused.
- **Row, file and used storage stay together.** The file is stored before the transaction and removed when it rolls
  back; on a delete it is removed after the commit. A crash can only leave a file without a row. A file the plan has no
  room for is refused before it is stored; the count in the transaction decides.
- **Reminders.** Every morning (08:00 of the workspace) `Actions\RaiseExpiryReminders` raises `AttachmentExpiring` once
  per file and date, `reminder_days` ahead. `reminded_for` remembers it.

## The listener of `AttachmentExpiring`

The event is raised inside the transaction that sets `reminded_for`. If a listener throws, the mark is rolled back, the
error is reported, and the file is tried again the next morning until its date has passed. So `Listeners\TellAboutExpiry`, and any
other one:

1. is not queued (no `ShouldQueue`), and stores its rows in that same transaction;
2. sends the push only after the commit (a job with `->afterCommit()`), because a rollback cannot take a message back. From
   there on the job's own retries count, not this module's.

## Settings

`config/attachments.php`: `ATTACHMENTS_DISK` (default the private `local` disk), `ATTACHMENTS_MAX_BYTES` (10 MB),
`ATTACHMENTS_LINK_MINUTES` (5), `ATTACHMENTS_REMINDER_DAYS` (14), and `uploads_per_minute` (30 for each user, not in the
environment). A change of the size, the link's time or the uploads per minute belongs in the contract's text too.

`php artisan attachments:prune-files [--dry-run]` deletes files older than a day that no row points at, also those of
workspaces that were removed for good. It looks at the disk that is set now, and keeps a file whose path any row has,
whatever disk that row names. Run it by hand, and never on a disk that another database shares.
