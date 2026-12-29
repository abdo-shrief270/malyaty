#!/usr/bin/env bash
# Starts one job on a server with a project's key, from a workflow. The server checks the job again by itself.
#
#   send-job.sh <project> "<job>"
#
# It reads, from the environment: JOB_KEY (the private key), SERVER_HOST, KNOWN_HOSTS (the server's own key, one line
# as ssh-keyscan prints it), and for jobs that fetch something: REGISTRY_USER and REGISTRY_TOKEN.
# SERVER_PORT is only for a test machine.
set -euo pipefail
stop() { echo "::error::$*"; exit 1; }
[ $# = 2 ] || { sed -n '4p' "$0"; exit 2; }
project="$1"; job="$2"
[[ "$project" =~ ^[a-z][a-z0-9]{1,15}$ ]] || stop "not a project's name"
[[ "$job" =~ ^[a-z-]{2,20}(\ [A-Za-z0-9.-]{1,64})?$ ]] || stop "not a job"
[ -n "${JOB_KEY:-}" ] || stop "this repository has no key for that server yet (see docs/stage-b.md, keys)"
[ -n "${SERVER_HOST:-}" ] && [ -n "${KNOWN_HOSTS:-}" ] || stop "this repository does not know the server's name or its own key yet"
[[ "$SERVER_HOST" =~ ^[A-Za-z0-9][A-Za-z0-9.:-]{0,252}$ ]] || stop "not a server's name"
umask 077
work="$(mktemp -d)"; trap 'rm -rf "$work"' EXIT
printf '%s\n' "${JOB_KEY//$'\r'/}" > "$work/key"
printf '%s\n' "${KNOWN_HOSTS//$'\r'/}" > "$work/known"
unset JOB_KEY
run() {
  ssh -i "$work/key" -p "${SERVER_PORT:-22}" -o BatchMode=yes -o IdentitiesOnly=yes -o IdentityAgent=none -o LogLevel=ERROR \
    -o StrictHostKeyChecking=yes -o UserKnownHostsFile="$work/known" -o GlobalKnownHostsFile=/dev/null \
    -o ConnectTimeout=20 -o ServerAliveInterval=30 -o ServerAliveCountMax=10 "$project@$SERVER_HOST" "$job"
}
code=0
case "$job" in
  deploy\ * | apply-settings\ *)
    [ -n "${REGISTRY_TOKEN:-}" ] || stop "this job needs a token for the registry"
    printf '%s %s\n' "${REGISTRY_USER:?}" "$REGISTRY_TOKEN" | run || code=$? ;;
  *) run < /dev/null || code=$? ;;
esac
[ "$code" != 255 ] || stop "the server could not be reached, or it refused this key. If a job had started already, it goes on by itself: look with the job status"
exit "$code"
