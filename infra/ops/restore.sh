#!/usr/bin/env bash
# Restores a backup made by backup.sh into a new database and an empty folder, then checks it against the manifest.
#
#   restore.sh <backup> <target-database> <target-files-folder>
#
# <backup> is one backup's folder: an rclone path ("b2:bucket/malyaty/20270101T003000Z") or file:///dir/<stamp>.
# It never writes into a database that exists or into a folder that holds something, so it cannot damage a running
# stack. Going live from it is a step of its own (README.md, "After a disaster").
#
# Environment: AGE_IDENTITY_FILE (required: the private key, brought to the server only for this), PG_EXEC and PGUSER as
# for backup.sh, DB_OWNER (default malyaty: the application's role, which owns what is restored).
set -euo pipefail

SRC="${1:?usage: restore.sh <backup> <target-database> <target-files-folder>}"
DB="${2:?target database}"
FILES="${3:?target files folder}"
: "${AGE_IDENTITY_FILE:?AGE_IDENTITY_FILE is required}"
PG_EXEC="${PG_EXEC-docker compose --project-directory /srv/malyaty exec -T postgres}"
PGUSER="${PGUSER:-postgres}"
DB_OWNER="${DB_OWNER:-malyaty}"
[[ "$DB" =~ ^[a-z][a-z0-9_]*$ ]] || { echo "a database name of small letters, digits and _ only" >&2; exit 2; }

WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT

# shellcheck disable=SC2086 # PG_EXEC is a command with arguments
psql_q() { $PG_EXEC psql -X -At -v ON_ERROR_STOP=1 -U "$PGUSER" -d "$1" -c "$2" < /dev/null; }

[[ -z "$(psql_q postgres "select 1 from pg_database where datname = '$DB'")" ]] || { echo "the database $DB exists: choose a new name" >&2; exit 2; }
[[ ! -e "$FILES" || -z "$(ls -A "$FILES")" ]] || { echo "the folder $FILES is not empty" >&2; exit 2; }

if [[ "$SRC" == file://* ]]; then cp "${SRC#file://}"/* "$WORK/"; else rclone copy "$SRC" "$WORK"; fi
manifest="$(ls "$WORK"/manifest-*.json)"
json() { python3 -I -c 'import json, sys; d = json.load(open(sys.argv[1]))
for key in sys.argv[2:]: d = d[key]
print("\n".join(f"{k} {v}" for k, v in d.items()) if isinstance(d, dict) else d)' "$manifest" "$@"; }

# Whole before anything is decrypted.
for part in db files; do
  archive="$(ls "$WORK/$part"-*.age)"
  [[ "$(sha256sum "$archive" | cut -d' ' -f1)" == "$(json sha256 "$part")" ]] || { echo "$part: the checksum does not match" >&2; exit 1; }
done

psql_q postgres "create database \"$DB\" owner \"$DB_OWNER\"" > /dev/null
# --role: everything belongs to the application's role, as on a new server, so row-level security applies to it.
# shellcheck disable=SC2086
age -d -i "$AGE_IDENTITY_FILE" "$WORK"/db-*.dump.age \
  | $PG_EXEC pg_restore --no-owner --no-privileges --exit-on-error --role "$DB_OWNER" -U "$PGUSER" -d "$DB"

mkdir -p "$FILES"
age -d -i "$AGE_IDENTITY_FILE" "$WORK"/files-*.tar.age | tar -C "$FILES" -xf -

failed=0
check() { # <what> <expected> <found>
  local status=ok
  [[ "$2" == "$3" ]] || { status=DIFFERENT; failed=1; }
  printf '%-32s %10s %10s  %s\n' "$1" "$2" "$3" "$status"
}
while read -r table want; do check "$table" "$want" "$(psql_q "$DB" "select count(*) from public.\"$table\"")"; done < <(json rows)
check "files" "$(json files)" "$(find "$FILES" -type f | wc -l)"
[[ "$(psql_q "$DB" "select migration from migrations order by id desc limit 1")" == "$(json migration)" ]] || { echo "the last migration is DIFFERENT" >&2; failed=1; }

if [[ $failed -ne 0 ]]; then echo "restore check FAILED (a row or two may differ when the backup ran during use)" >&2; exit 1; fi
echo "backup $(json created_at) restored into $DB and $FILES: everything matches"
