# Operations scripts

Backups, the restore check and the server's alarm (WP-705). `deploy.yml` copies them to `/srv/malyaty/ops/` with every
release. They need `age`, `curl`, `python3` and, for a bucket, `rclone` on the server. Postgres tools are not needed: the
scripts use the ones in the stack's `postgres` container.

| Script | What it does | When |
|---|---|---|
| `backup.sh` | Dumps the database and packs the uploaded files, both encrypted with `age` as they are written; adds a manifest with the row count of every table and checksums; uploads all three | every night |
| `restore.sh` | Restores a backup into a **new** database and an **empty** folder and compares everything with the manifest | before opening to people, then monthly |
| `host-alert.sh` | Load, memory, disk, containers, the public address, failed jobs, logged errors and the age of the last backup. One message when something starts, one when all is well | every 5 minutes |

The privacy policy says: a backup every night, encrypted before it leaves the server, and gone after **30 days**. The
bucket's lifecycle rule does the last part, so it is not optional.

## Set up once

1. **Tools**, as root: `apt install rclone`, and `age` 1.3 or newer from
   [its releases](https://github.com/FiloSottile/age/releases) into `/usr/local/bin`. Ubuntu 24.04 brings 1.1.1, which cannot
   use the post-quantum keys that `age-keygen` makes by default since 1.4. On a server with other projects, put `age` into
   `/opt/malyaty/bin` instead, so that it replaces nothing.
2. **The key pair, on your own computer, not on the server:** `age-keygen -o malyaty-backup.key`. Keep the file in a
   password manager, in two places. Without it no backup can be opened, and nobody can make it again.
3. **The public key** (`age-keygen -y malyaty-backup.key`) goes on the server into `/etc/malyaty/backup-recipients.txt`.
4. **The bucket**, at another company than the server's (Backblaze B2 or Cloudflare R2, for example): private, with a
   lifecycle rule that deletes files after 30 days, and a key that may write to this bucket only. Then `rclone config` as
   root, with the name `backup`. For a key of one bucket at Cloudflare R2, add `no_check_bucket = true`.
   Beside other projects, keep it in a file of its own: `rclone --config /etc/malyaty/rclone.conf config`.
5. **`/etc/malyaty/ops.env`**, mode 600, owner root:

   ```bash
   DEST=backup:malyaty-backups/production
   AGE_RECIPIENTS_FILE=/etc/malyaty/backup-recipients.txt
   ALERT_WEBHOOK_URL=https://…
   ```

   With the separate places above, two more lines: `PATH=/opt/malyaty/bin:$PATH` and `RCLONE_CONFIG=/etc/malyaty/rclone.conf`.
   `ALERT_WEBHOOK_URL` is an incoming webhook of a chat (Slack, Google Chat, Mattermost; Discord with `/slack` at the end).
6. **`/etc/cron.d/malyaty`** (UTC; 00:30 UTC is 02:30 or 03:30 in Cairo):

   ```bash
   PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
   30 0 * * * root set -a; . /etc/malyaty/ops.env; /srv/malyaty/ops/backup.sh >> /var/log/malyaty-backup.log 2>&1
   */5 * * * * root set -a; . /etc/malyaty/ops.env; /srv/malyaty/ops/host-alert.sh > /dev/null
   ```

7. **Try both now:** `set -a; . /etc/malyaty/ops.env; /srv/malyaty/ops/backup.sh; /srv/malyaty/ops/host-alert.sh --test`.
8. **A check from outside.** The alarm runs on the server, so it is silent when the whole server is down. Let an uptime
   service ask for `https://api.<domain>/up` and `https://<domain>/` every few minutes.

## Try a restore

```bash
set -a; . /etc/malyaty/ops.env; set +a
AGE_IDENTITY_FILE=/root/malyaty-backup.key \
  /srv/malyaty/ops/restore.sh backup:malyaty-backups/production/<stamp> malyaty_restore /srv/restore/files
```

It lists every table with the expected and the found count. Afterwards drop the database and the folder, and delete the
private key from the server.

## After a disaster

On a new server set up as in `infra/prod/README.md`, with the **same `APP_KEY`** (two-factor secrets cannot be read
without it), after the first deploy:

1. `docker compose stop app horizon scheduler`
2. Restore into the database `malyaty_new` and the folder `/srv/malyaty/files_new` with `restore.sh`.
3. `docker compose exec postgres psql -U postgres -c 'alter database malyaty rename to malyaty_empty' -c 'alter database malyaty_new rename to malyaty'`
4. `mv files files_empty && mv files_new files && chown -R 33:33 files`
5. Run `deploy.sh` again with the same tags: it migrates and starts everything.
6. `docker compose exec app php artisan account:purge` removes again what was due for removal since that backup.
