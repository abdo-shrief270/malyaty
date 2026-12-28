#!/usr/bin/env bash
# Looks after a server every five minutes and tells ALERT_WEBHOOK_URL when something is wrong, once per problem, and
# once more when all is well again. `--test` sends a test message. It sends counts and names only, never a log line: those
# may hold what people recorded.
#
# Checks: load, memory, disk, the containers, the API through its public address, jobs that failed (emails), errors in the
# log, and the age of the last backup.
#
# Environment: ALERT_WEBHOOK_URL (required; takes {"text": ...}, as Slack, Google Chat and Mattermost do, and Discord with
# /slack at the end of its address), STACK_DIR (default /srv/malyaty), STATE_DIR (default /var/lib/malyaty),
# LOAD_PER_CPU_MAX (2.0), MEM_AVAILABLE_MIN_PCT (10), DISK_USED_MAX_PCT (85), DISK_PATHS (/), BACKUP_MAX_HOURS (26; 0 where
# no backups are made, such as staging).
set -euo pipefail

: "${ALERT_WEBHOOK_URL:?ALERT_WEBHOOK_URL is required}"
STACK_DIR="${STACK_DIR:-/srv/malyaty}"
STATE_DIR="${STATE_DIR:-/var/lib/malyaty}"
LOAD_PER_CPU_MAX="${LOAD_PER_CPU_MAX:-2.0}"
MEM_AVAILABLE_MIN_PCT="${MEM_AVAILABLE_MIN_PCT:-10}"
DISK_USED_MAX_PCT="${DISK_USED_MAX_PCT:-85}"
DISK_PATHS="${DISK_PATHS:-/}"
BACKUP_MAX_HOURS="${BACKUP_MAX_HOURS:-26}"
HOST="$(hostname)"

send() {
  curl -fsS -m 10 -H 'Content-Type: application/json' \
    -d "$(python3 -I -c 'import json, sys; print(json.dumps({"text": sys.argv[1]}))' "$1")" "$ALERT_WEBHOOK_URL" > /dev/null
}

if [[ "${1:-}" == "--test" ]]; then
  send "Malyaty test alert from $HOST: alerts reach this channel."
  echo "test alert sent"
  exit 0
fi

mkdir -p "$STATE_DIR"
problems=()
dc() { docker compose --project-directory "$STACK_DIR" "$@" < /dev/null; }

# The server. No changing numbers in a problem's text, or every run would be a new problem.
awk -v max="$LOAD_PER_CPU_MAX" -v cpus="$(nproc)" '{exit !($1 / cpus > max)}' /proc/loadavg && problems+=("the load is high")
awk -v min="$MEM_AVAILABLE_MIN_PCT" '/^MemTotal:/ {t = $2} /^MemAvailable:/ {a = $2} END {exit !(a * 100 / t < min)}' /proc/meminfo && problems+=("memory is almost full")
for path in $DISK_PATHS; do
  used="$(df -P "$path" | awk 'NR == 2 {gsub("%", "", $5); print $5}')"
  (( used <= DISK_USED_MAX_PCT )) || problems+=("the disk at $path is over $DISK_USED_MAX_PCT% full")
done

# The stack.
running="$(dc ps --status running --services 2> /dev/null || true)"
for service in caddy app horizon scheduler postgres redis; do
  grep -qx "$service" <<< "$running" || problems+=("$service is not running")
done
api_host="$(sed -n 's/^API_HOST=//p' "$STACK_DIR/.env")"
curl -fsS -m 15 --retry 2 --retry-delay 3 --retry-all-errors "https://$api_host/up" > /dev/null 2>&1 || problems+=("https://$api_host/up does not answer")
failed_jobs="$(dc exec -T postgres psql -X -At -U postgres -d malyaty -c "select count(*) from failed_jobs where failed_at > now() - interval '1 hour'" 2> /dev/null || echo 0)"
(( failed_jobs == 0 )) || problems+=("background jobs failed in the last hour (emails may not arrive)")
errors="$(dc logs --since 5m --no-log-prefix app horizon scheduler 2> /dev/null | grep -cE '\.(ERROR|CRITICAL|ALERT|EMERGENCY):' || true)"
(( errors == 0 )) || problems+=("the application logged errors")
if (( BACKUP_MAX_HOURS > 0 )); then
  last="$(cat "$STATE_DIR/last-backup" 2> /dev/null || echo 0)"
  (( $(date -u +%s) - last <= BACKUP_MAX_HOURS * 3600 )) || problems+=("no backup in the last $BACKUP_MAX_HOURS hours")
fi

state="$STATE_DIR/active-problems"
if (( ${#problems[@]} )); then
  summary="$(printf '%s; ' "${problems[@]}")"
  summary="${summary%; }"
  if [[ "$(cat "$state" 2> /dev/null || true)" != "$summary" ]]; then
    send "Malyaty on $HOST: $summary"
    echo "$summary" > "$state"
  fi
  echo "PROBLEM: $summary"
elif [[ -s "$state" ]]; then
  send "Malyaty on $HOST is well again (was: $(cat "$state"))"
  rm -f "$state"
  echo "well again"
else
  echo "ok"
fi
