#!/usr/bin/env bash
# Nightly off-site backup of a server's stack (README.md here).
#
# 1. pg_dump -Fc of the database, encrypted with age to the recipients in AGE_RECIPIENTS_FILE.
# 2. A tar of the uploaded files, encrypted the same way.
# 3. A manifest with the row count of every table and the SHA-256 of both archives, for the restore check.
# 4. Upload of the three files to DEST: an rclone remote ("b2:bucket/malyaty") or a local directory ("file:///path").
#
# Nothing unencrypted is written or leaves the server: dump and tar are piped straight into age, and the private key is
# not on the server. The dump is made by `postgres`, not by the application's role: row-level security applies to that
# one, and pg_dump stops at the first table whose rows it may not all see.
#
# Environment:
#   DEST                 rclone remote path or file:///dir                    (required)
#   AGE_RECIPIENTS_FILE  age public keys, one per line                         (required)
#   FILES_ROOT           uploaded files                                        (default /srv/malyaty/files)
#   PG_EXEC              command prefix to reach Postgres                      (default: the stack's postgres container)
#   PGDATABASE           (default malyaty)   PGUSER (default postgres)
#   KEEP_DAYS            for file:// only: older backups are deleted           (default 30; a bucket has a lifecycle rule)
#   STATE_DIR            where the time of the last good backup is kept        (default /var/lib/malyaty)
#   ALERT_WEBHOOK_URL    optional: POSTed {"text": ...} when the backup fails
set -euo pipefail

FILES_ROOT="${FILES_ROOT:-/srv/malyaty/files}"
PG_EXEC="${PG_EXEC-docker compose --project-directory /srv/malyaty exec -T postgres}"
PGDATABASE="${PGDATABASE:-malyaty}"
PGUSER="${PGUSER:-postgres}"
KEEP_DAYS="${KEEP_DAYS:-30}"
STATE_DIR="${STATE_DIR:-/var/lib/malyaty}"
STAMP="$(date -u +%Y%m%dT%H%M%SZ)"
WORK="$(mktemp -d)"

fail() {
  trap - ERR
  echo "backup failed: $1" >&2
  if [[ -n "${ALERT_WEBHOOK_URL:-}" ]]; then
    curl -fsS -m 10 -H 'Content-Type: application/json' \
      -d "{\"text\":\"Malyaty backup failed on $(hostname): $1\"}" "$ALERT_WEBHOOK_URL" > /dev/null || true
  fi
  exit 1
}
trap 'rm -rf "$WORK"' EXIT
trap 'fail "line $LINENO"' ERR

[[ -n "${DEST:-}" ]] || fail "DEST is not set"
[[ -s "${AGE_RECIPIENTS_FILE:-}" ]] || fail "no age recipients"
[[ -d "$FILES_ROOT" ]] || fail "files folder missing: $FILES_ROOT"

# shellcheck disable=SC2086 # PG_EXEC is a command with arguments
psql_q() { $PG_EXEC psql -X -At -v ON_ERROR_STOP=1 -U "$PGUSER" -d "$PGDATABASE" -c "$1" < /dev/null; }

# 1. database
# shellcheck disable=SC2086
$PG_EXEC pg_dump -Fc --no-owner --no-privileges -U "$PGUSER" -d "$PGDATABASE" < /dev/null \
  | age -R "$AGE_RECIPIENTS_FILE" -o "$WORK/db-$STAMP.dump.age"

# 2. uploaded files, with relative paths so that they restore into any folder. A file that goes away meanwhile is no
#    failure (tar answers 1); anything worse is.
{ tar -C "$FILES_ROOT" --warning=no-file-changed -cf - . || [[ $? -eq 1 ]]; } \
  | age -R "$AGE_RECIPIENTS_FILE" -o "$WORK/files-$STAMP.tar.age"

# 3. manifest: counts prove a restore without showing any content
tables="$(psql_q "select tablename from pg_tables where schemaname = 'public' order by 1")"
[[ -n "$tables" ]] || fail "the database has no tables"
count_sql="$(while read -r t; do printf "select '%s', count(*) from public.\"%s\" union all " "$t" "$t"; done <<< "$tables")"
rows="$(psql_q "${count_sql% union all } order by 1" | awk -F'|' '{printf "%s    \"%s\": %s", (NR > 1 ? ",\n" : ""), $1, $2}')"
migration="$(psql_q "select migration from migrations order by id desc limit 1")"
cat > "$WORK/manifest-$STAMP.json" <<JSON
{
  "created_at": "$STAMP",
  "host": "$(hostname)",
  "migration": "$migration",
  "files": $(find "$FILES_ROOT" -type f | wc -l),
  "rows": {
$rows
  },
  "sha256": {
    "db": "$(sha256sum "$WORK/db-$STAMP.dump.age" | cut -d' ' -f1)",
    "files": "$(sha256sum "$WORK/files-$STAMP.tar.age" | cut -d' ' -f1)"
  }
}
JSON

# 4. upload
if [[ "$DEST" == file://* ]]; then
  root="${DEST#file://}"
  mkdir -p "$root/$STAMP"
  cp "$WORK"/* "$root/$STAMP/"
  find "$root" -mindepth 1 -maxdepth 1 -type d -name '20??????T??????Z' -mtime +"$KEEP_DAYS" -exec rm -rf {} +
else
  rclone copy --no-traverse "$WORK" "$DEST/$STAMP"
fi

mkdir -p "$STATE_DIR"
date -u +%s > "$STATE_DIR/last-backup"
echo "backup $STAMP: $(du -ch "$WORK"/*.age | tail -1 | cut -f1) to $DEST/$STAMP"
